<?php

namespace Tests\Feature;

use App\Models\Shipping\ShippingSetting;
use App\Services\Shipping\CartWeightCalculator;
use App\Services\Shipping\ProductWeightCatalog;
use App\Services\Shipping\StandardShippingModifier;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoProductsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Lunar\Facades\ShippingManifest;
use Lunar\Models\Cart;
use Lunar\Models\Channel;
use Lunar\Models\Country;
use Lunar\Models\Currency;
use Lunar\Models\ProductVariant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Unidades de peso de las variantes. Lunar crea weight_unit con "mm" por
 * omisión; solo kg, g y lbs son de masa. Una unidad vacía, desconocida o de
 * longitud nunca se lee como kg: el checkout usa el peso por pieza (sin
 * cambiar tarifas) y la preparación de Envia manda el pedido a revisión.
 */
class WeightUnitTest extends TestCase
{
    use RefreshDatabase;

    private function variant(mixed $value, ?string $unit): ProductVariant
    {
        return new ProductVariant(['weight_value' => $value, 'weight_unit' => $unit]);
    }

    // ── Conversión ──────────────────────────────────────────────────────

    public function test_grams_are_converted_to_kilograms(): void
    {
        $weight = CartWeightCalculator::variantWeight($this->variant(500, 'g'));

        $this->assertSame(CartWeightCalculator::VALID, $weight['status']);
        $this->assertEqualsWithDelta(0.5, $weight['kg'], 0.000001);
    }

    public function test_kilograms_stay_as_kilograms(): void
    {
        $this->assertEqualsWithDelta(2.0, CartWeightCalculator::variantKg($this->variant(2, 'kg')), 0.000001);
    }

    public function test_pounds_are_converted_to_kilograms(): void
    {
        $this->assertEqualsWithDelta(0.453592, CartWeightCalculator::variantKg($this->variant(1, 'lbs')), 0.000001);
    }

    public function test_unit_case_and_spaces_are_ignored(): void
    {
        $this->assertEqualsWithDelta(1.5, CartWeightCalculator::variantKg($this->variant(1.5, ' KG ')), 0.000001);
        $this->assertEqualsWithDelta(0.25, CartWeightCalculator::variantKg($this->variant(250, 'G')), 0.000001);
    }

    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function invalidUnits(): array
    {
        return [
            'vacía' => ['', 'unidad de peso vacía'],
            'nula' => [null, 'unidad de peso vacía'],
            'longitud mm' => ['mm', "unidad 'mm' es de longitud, no de masa"],
            'longitud cm' => ['cm', "unidad 'cm' es de longitud, no de masa"],
            'longitud m' => ['m', "unidad 'm' es de longitud, no de masa"],
            'longitud in' => ['in', "unidad 'in' es de longitud, no de masa"],
            'desconocida' => ['xyz', "unidad de peso 'xyz' desconocida"],
            'onzas (Lunar no las permite)' => ['oz', "unidad de peso 'oz' desconocida"],
        ];
    }

    #[DataProvider('invalidUnits')]
    public function test_invalid_units_are_never_read_as_kilograms(?string $unit, string $reason): void
    {
        $weight = CartWeightCalculator::variantWeight($this->variant(550, $unit));

        $this->assertSame(CartWeightCalculator::INVALID_UNIT, $weight['status']);
        $this->assertNull($weight['kg']);
        $this->assertSame($reason, $weight['reason']);
        $this->assertNull(CartWeightCalculator::variantKg($this->variant(550, $unit)));
    }

    public function test_zero_weight_is_missing_whatever_the_unit(): void
    {
        foreach (['mm', 'g', 'kg', '', null] as $unit) {
            $weight = CartWeightCalculator::variantWeight($this->variant(0, $unit));
            $this->assertSame(CartWeightCalculator::MISSING, $weight['status']);
            $this->assertNull($weight['kg']);
        }

        $this->assertSame(CartWeightCalculator::MISSING, CartWeightCalculator::variantWeight(null)['status']);
    }

    // ── Checkout ────────────────────────────────────────────────────────

    /**
     * Carrito con el peso indicado en la primera variante y, opcionalmente,
     * otra variante; devuelve [carrito calculado, variante].
     */
    private function cart(mixed $value, ?string $unit, int $quantity = 1, ?array $second = null): Cart
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);
        ShippingSetting::query()->first()->update(['free_shipping_from' => null]);

        $variants = ProductVariant::query()->whereHas('product', fn ($q) => $q->where('status', 'published'))->take(2)->get();
        $variants[0]->update(['stock' => 100, 'weight_value' => $value, 'weight_unit' => $unit]);

        $cart = Cart::query()->create([
            'currency_id' => Currency::query()->where('default', true)->value('id'),
            'channel_id' => Channel::query()->where('default', true)->value('id'),
        ]);
        $cart->add($variants[0], $quantity);

        if ($second) {
            $variants[1]->update(['stock' => 100, 'weight_value' => $second[0], 'weight_unit' => $second[1]]);
            $cart->add($variants[1], $second[2]);
        }

        $cart->setShippingAddress([
            'first_name' => 'Ana',
            'last_name' => 'López',
            'line_one' => 'Calle 1',
            'city' => 'Ciudad',
            'state' => 'Estado',
            'postcode' => '44720',
            'country_id' => Country::query()->where('iso2', 'MX')->value('id'),
            'contact_email' => 'ana@example.com',
            'contact_phone' => '5555555555',
        ]);

        $cart = $cart->refresh()->calculate();
        $cart->setShippingOption(ShippingManifest::getOption($cart, StandardShippingModifier::IDENTIFIER));

        return $cart->refresh()->calculate();
    }

    private function shipping(Cart $cart): float
    {
        return $cart->shippingSubTotal->value / 100;
    }

    public function test_checkout_uses_the_default_weight_for_a_length_unit(): void
    {
        Log::spy();

        // 550 "mm": antes se leía como 550 kg → $90 + 540 × $15 de recargo.
        $cart = $this->cart(550, 'mm');

        $this->assertEqualsWithDelta(1.0, app(CartWeightCalculator::class)->forCart($cart), 0.000001);
        // Local 44720 = $79 y 1 kg cae en el rango sin recargo: igual que sin peso.
        $this->assertSame(79.0, $this->shipping($cart));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'shipping.weight.invalid_unit'
            && $context['unit'] === 'mm')->atLeast()->once();
    }

    public function test_checkout_charge_with_invalid_unit_equals_a_product_without_weight(): void
    {
        $cart = $this->cart(550, 'xyz', 4);
        $invalid = $this->shipping($cart);

        // Mismo carrito, ahora sin peso capturado.
        $cart->lines->first()->purchasable->update(['weight_value' => 0, 'weight_unit' => 'mm']);
        $missing = $this->shipping($cart->refresh()->calculate());

        // 4 piezas × 1 kg (peso por pieza) = 4 kg → rango "hasta 5 kg" (+$40).
        $this->assertSame(79.0 + 40.0, $invalid);
        $this->assertSame($missing, $invalid);
    }

    public function test_checkout_adds_valid_grams_and_kilograms(): void
    {
        // 3 × 500 g + 2 × 1.5 kg = 4.5 kg → rango "hasta 5 kg" (+$40).
        $cart = $this->cart(500, 'g', 3, [1.5, 'kg', 2]);

        $this->assertEqualsWithDelta(4.5, app(CartWeightCalculator::class)->forCart($cart), 0.000001);
        $this->assertSame(79.0 + 40.0, $this->shipping($cart));
    }

    // ── Catálogo de pesos y comando productos:pesos ─────────────────────

    private function seedCatalog(): ProductVariant
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);

        $variant = ProductVariant::query()->firstOrFail();
        $variant->update(['weight_value' => 0, 'weight_unit' => 'mm']);

        config(['product_weights' => [
            $variant->sku => ['grams' => 560, 'status' => 'estimado', 'note' => '500 ml + envase'],
            'SKU-QUE-NO-EXISTE' => ['grams' => 100, 'status' => 'por_verificar'],
        ]]);

        return $variant;
    }

    public function test_catalog_flags_only_the_exact_unverified_weight(): void
    {
        $variant = $this->seedCatalog();
        $catalog = app(ProductWeightCatalog::class);

        $this->assertNull($catalog->unverified($variant)); // aún sin peso

        $variant->update(['weight_value' => 560, 'weight_unit' => 'g']);
        $this->assertSame('estimado', $catalog->unverified($variant));

        $variant->update(['weight_value' => 0.56, 'weight_unit' => 'kg']);
        $this->assertSame('estimado', $catalog->unverified($variant)); // mismo peso en otra unidad

        $variant->update(['weight_value' => 575, 'weight_unit' => 'g']);
        $this->assertNull($catalog->unverified($variant)); // capturado en el panel
    }

    public function test_weights_command_simulation_changes_nothing(): void
    {
        $variant = $this->seedCatalog();

        $this->artisan('productos:pesos', ['--simular' => true])
            ->expectsOutputToContain('1 por actualizar · 0 sin cambio · 1 no encontrados')
            ->expectsOutputToContain('NO están verificados')
            ->expectsOutputToContain('Simulación: no se modificó nada.')
            ->assertSuccessful();

        $variant->refresh();
        $this->assertEquals(0, $variant->weight_value);
        $this->assertSame('mm', $variant->weight_unit);
    }

    public function test_weights_command_without_dimensions_applies_only_weight_and_unit_after_confirming(): void
    {
        $variant = $this->seedCatalog();
        $before = $variant->only(['stock', 'length_value', 'length_unit', 'sku']);

        $this->artisan('productos:pesos')
            ->expectsConfirmation('¿Aplicar 1 cambios de peso y medidas?', 'no')
            ->expectsOutputToContain('Cancelado')
            ->assertSuccessful();
        $this->assertEquals(0, $variant->fresh()->weight_value);

        $this->artisan('productos:pesos', ['--force' => true])
            ->expectsOutputToContain('1 variantes actualizadas.')
            ->assertSuccessful();

        $variant->refresh();
        $this->assertEquals(560, $variant->weight_value);
        $this->assertSame('g', $variant->weight_unit);
        $this->assertSame($before, $variant->only(['stock', 'length_value', 'length_unit', 'sku']));
        // Cargado, pero sigue siendo una estimación.
        $this->assertSame('estimado', app(ProductWeightCatalog::class)->unverified($variant));
    }

    public function test_weights_command_never_marks_weights_as_verified(): void
    {
        $variant = $this->seedCatalog();
        config(['product_weights' => [$variant->sku => ['grams' => 150, 'status' => 'por_verificar']]]);
        $configFile = file_get_contents(config_path('product_weights.php'));

        $this->artisan('productos:pesos', ['--force' => true])->assertSuccessful();

        $variant->refresh();
        $this->assertEquals(150, $variant->weight_value);
        // El estado solo sale del catálogo y el comando no lo escribe.
        $this->assertSame('por_verificar', app(ProductWeightCatalog::class)->unverified($variant));
        $this->assertSame('por_verificar', config("product_weights.{$variant->sku}.status"));
        $this->assertSame($configFile, file_get_contents(config_path('product_weights.php')));
        $this->assertNotContains(ProductWeightCatalog::VERIFIED, array_column(app(ProductWeightCatalog::class)->entries(), 'status'));
    }

    // ── Medidas ─────────────────────────────────────────────────────────

    public function test_catalog_reads_dimensions_and_ignores_invalid_ones(): void
    {
        config(['product_weights' => [
            'OK' => ['grams' => 500, 'dimensions' => [9, 5.5, '20'], 'status' => 'estimado'],
            'SIN' => ['grams' => 500, 'status' => 'estimado'],
            'CERO' => ['grams' => 500, 'dimensions' => [9, 0, 20], 'status' => 'estimado'],
            'DOS' => ['grams' => 500, 'dimensions' => [9, 5], 'status' => 'estimado'],
            'TEXTO' => ['grams' => 500, 'dimensions' => [9, 'x', 20], 'status' => 'estimado'],
            'RARO' => ['grams' => 500, 'status' => 'inventado'],
        ]]);

        $entries = app(ProductWeightCatalog::class)->entries();

        $this->assertSame([9.0, 5.5, 20.0], $entries['OK']['dimensions']);
        foreach (['SIN', 'CERO', 'DOS', 'TEXTO'] as $sku) {
            $this->assertNull($entries[$sku]['dimensions'], $sku);
        }
        // Un estado desconocido nunca cuenta como verificado.
        $this->assertSame('por_verificar', $entries['RARO']['status']);
        $this->assertSame(0.99, ProductWeightCatalog::liters([9, 5.5, 20]));
    }

    public function test_shipped_catalog_has_26_unverified_products_with_weight_and_dimensions(): void
    {
        $entries = require config_path('product_weights.php');
        $parsed = app(ProductWeightCatalog::class)->entries();

        $this->assertCount(26, $entries);
        $this->assertCount(26, $parsed);
        foreach ($entries as $sku => $entry) {
            // Estado escrito explícitamente y nunca "verificado" (solo se pone a mano al pesar y medir).
            $this->assertContains($entry['status'], ['estimado', 'por_verificar'], $sku);
            $this->assertGreaterThan(0, $entry['grams'], $sku);
            $this->assertNotNull(ProductWeightCatalog::dimensions($entry['dimensions'] ?? null), $sku);
            $this->assertNotEmpty($entry['note'] ?? null, $sku);
        }
        $this->assertSame(
            ['estimado' => 21, 'por_verificar' => 5],
            collect($entries)->countBy('status')->sortKeys()->all(),
        );
    }

    public function test_weights_command_syncs_weight_dimensions_and_volume(): void
    {
        $variant = $this->seedCatalog();
        $variant->update(['stock' => 7, 'length_value' => 0, 'length_unit' => 'mm', 'width_value' => 0, 'width_unit' => 'mm', 'height_value' => 0, 'height_unit' => 'mm', 'volume_value' => 0, 'volume_unit' => 'mm']);
        config(['product_weights' => [$variant->sku => ['grams' => 660, 'dimensions' => [9, 5.5, 20], 'status' => 'estimado']]]);

        // La simulación muestra las medidas nuevas y no toca nada.
        $this->artisan('productos:pesos', ['--simular' => true])
            ->expectsOutputToContain('9 × 5.5 × 20 cm')
            ->expectsOutputToContain('1 por actualizar · 0 sin cambio · 0 no encontrados')
            ->assertSuccessful();
        $this->assertEquals(0, $variant->fresh()->length_value);
        $this->assertSame('mm', $variant->fresh()->length_unit);

        $this->artisan('productos:pesos', ['--force' => true])->assertSuccessful();

        $variant->refresh();
        $this->assertEquals(660, $variant->weight_value);
        $this->assertSame('g', $variant->weight_unit);
        $this->assertEquals([9, 5.5, 20], [(float) $variant->length_value, (float) $variant->width_value, (float) $variant->height_value]);
        $this->assertSame(['cm', 'cm', 'cm'], [$variant->length_unit, $variant->width_unit, $variant->height_unit]);
        $this->assertEquals(0.99, (float) $variant->volume_value); // 9 × 5.5 × 20 = 990 ml
        $this->assertSame('l', $variant->volume_unit);
        $this->assertSame(7, (int) $variant->stock); // nada más del producto
        $this->assertSame('estimado', app(ProductWeightCatalog::class)->unverified($variant));

        // Catálogo y base coinciden: una segunda pasada no cambia nada.
        $this->artisan('productos:pesos', ['--simular' => true])
            ->expectsOutputToContain('0 por actualizar · 1 sin cambio · 0 no encontrados')
            ->assertSuccessful();
        $this->artisan('productos:pesos', ['--force' => true])
            ->expectsOutputToContain('No hay nada que actualizar.')
            ->assertSuccessful();
    }

    public function test_weights_command_detects_a_dimension_that_no_longer_matches(): void
    {
        $variant = $this->seedCatalog();
        config(['product_weights' => [$variant->sku => ['grams' => 560, 'dimensions' => [7, 7, 20], 'status' => 'estimado']]]);
        $this->artisan('productos:pesos', ['--force' => true])->assertSuccessful();

        // Alguien cambió solo el alto en el panel.
        $variant->update(['height_value' => 21]);

        $this->artisan('productos:pesos', ['--simular' => true])
            ->expectsOutputToContain('1 por actualizar · 0 sin cambio')
            ->assertSuccessful();
        $this->assertEquals(21, $variant->fresh()->height_value);
    }
}
