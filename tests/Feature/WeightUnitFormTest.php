<?php

namespace Tests\Feature;

use App\Filament\Extensions\ProductWeightUnitExtension;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoProductsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Lunar\Admin\Filament\Resources\ProductResource\Pages\ListProducts;
use Lunar\Admin\Filament\Resources\ProductResource\Pages\ManageProductShipping;
use Lunar\Admin\Filament\Resources\ProductVariantResource\Pages\ManageVariantShipping;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Product;
use Lunar\Models\ProductType;
use Lunar\Models\ProductVariant;
use Tests\TestCase;

/**
 * Migración 2026_12_15 (weight_unit nace en "g") y pestaña "Envío" del
 * producto/variante en el panel de Lunar: una variante nueva muestra "g",
 * editar no cambia la unidad sin que el personal la elija, y no se puede
 * guardar un peso con una unidad que no es de masa.
 */
class WeightUnitFormTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_15_000000_change_default_weight_unit_on_product_variants.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);

        $this->actingAs(Staff::query()->create([
            'first_name' => 'Diego', 'last_name' => 'IFIX', 'email' => 'staff@example.com',
            'password' => bcrypt('password'), 'admin' => true,
        ]), 'staff');
    }

    private function table(): string
    {
        return config('lunar.database.table_prefix').'product_variants';
    }

    /**
     * @return array<string, ?string> valor por omisión de cada columna *_unit
     */
    private function unitDefaults(): array
    {
        return collect(Schema::getColumns($this->table()))
            ->filter(fn (array $column) => str_ends_with($column['name'], '_unit'))
            ->mapWithKeys(fn (array $column) => [$column['name'] => trim((string) $column['default'], "'\"")])
            ->all();
    }

    /**
     * Producto nuevo creado igual que el botón "Nuevo producto" de Lunar.
     */
    private function newProduct(): Product
    {
        return ListProducts::createRecord([
            'name' => collect(['es' => 'Producto nuevo', 'en' => 'New product']),
            'product_type_id' => ProductType::query()->value('id'),
            'sku' => 'IFX-NUEVO-'.uniqid(),
            'base_price' => 100,
        ], Product::class);
    }

    private function singleVariantProduct(array $weight): Product
    {
        $product = $this->newProduct();
        $product->variants()->first()->update($weight);

        return $product;
    }

    // ── Migración ───────────────────────────────────────────────────────

    public function test_migration_only_changes_the_weight_unit_default(): void
    {
        $this->assertSame('g', $this->unitDefaults()['weight_unit']);
        foreach (['length_unit', 'width_unit', 'height_unit', 'volume_unit'] as $column) {
            $this->assertSame('mm', $this->unitDefaults()[$column], $column);
        }
        $this->assertTrue(collect(Schema::getColumns($this->table()))->firstWhere('name', 'weight_unit')['nullable']);
    }

    public function test_migration_does_not_touch_existing_rows_up_or_down(): void
    {
        ProductVariant::query()->first()->update(['weight_value' => 550, 'weight_unit' => 'mm']);
        ProductVariant::query()->skip(1)->first()->update(['weight_value' => 2, 'weight_unit' => 'kg']);
        $snapshot = fn () => DB::table($this->table())->orderBy('id')
            ->get(['id', 'weight_value', 'weight_unit', 'length_unit', 'width_unit', 'height_unit', 'volume_unit'])
            ->map(fn ($row) => (array) $row)->all();
        $before = $snapshot();

        $migration = require base_path(self::MIGRATION);

        $migration->down();
        $this->assertSame('mm', $this->unitDefaults()['weight_unit']);
        $this->assertEquals($before, $snapshot());

        $migration->up();
        $this->assertSame('g', $this->unitDefaults()['weight_unit']);
        $this->assertEquals($before, $snapshot());
    }

    // ── Variante nueva ──────────────────────────────────────────────────

    public function test_new_variant_is_born_in_grams_and_the_form_shows_g(): void
    {
        $product = $this->newProduct();
        $variant = $product->variants()->first()->fresh();

        $this->assertSame('g', $variant->weight_unit);
        $this->assertSame('mm', $variant->length_unit); // medidas sin cambio

        Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
            ->assertSet('dimensions.weight_unit', 'g')
            ->set('dimensions.weight_value', 450)
            ->call('save')
            ->assertHasNoErrors();

        $variant->refresh();
        $this->assertEquals(450, $variant->weight_value);
        $this->assertSame('g', $variant->weight_unit);
    }

    // ── Variante existente ──────────────────────────────────────────────

    public function test_editing_keeps_the_saved_unit(): void
    {
        $product = $this->singleVariantProduct(['weight_value' => 1.2, 'weight_unit' => 'kg']);

        Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
            ->assertSet('dimensions.weight_unit', 'kg')
            ->set('dimensions.weight_value', 1.3)
            ->call('save')
            ->assertHasNoErrors();

        $variant = $product->variants()->first();
        $this->assertSame('kg', $variant->weight_unit); // no pasa a "g" por el nuevo valor por omisión
        $this->assertEquals(1.3, $variant->weight_value);
    }

    public function test_a_variant_without_weight_keeps_its_old_unit_when_saved(): void
    {
        $product = $this->singleVariantProduct(['weight_value' => 0, 'weight_unit' => 'mm']);

        Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
            ->assertSet('dimensions.weight_unit', 'mm')
            ->set('shippable', false)
            ->call('save')
            ->assertHasNoErrors();

        // Ni se corrige ni se cambia en silencio: sigue "mm" y sin peso.
        $variant = $product->variants()->first();
        $this->assertSame('mm', $variant->weight_unit);
        $this->assertEquals(0, $variant->weight_value);
    }

    // ── Unidades inválidas desde el formulario ──────────────────────────

    public function test_weight_with_a_length_unit_cannot_be_saved(): void
    {
        $product = $this->singleVariantProduct(['weight_value' => 0, 'weight_unit' => 'mm']);

        $page = Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
            ->set('dimensions.weight_value', 500)
            ->call('save')
            ->assertHasErrors(['dimensions.weight_value']);

        $this->assertStringContainsString("'mm', que no es de masa", $page->errors()->first('dimensions.weight_value'));
        $this->assertEquals(0, $product->variants()->first()->weight_value); // no se guardó nada

        // Al elegir la unidad sí se guarda.
        $page->set('dimensions.weight_unit', 'g')->call('save')->assertHasNoErrors();
        $variant = $product->variants()->first();
        $this->assertEquals(500, $variant->weight_value);
        $this->assertSame('g', $variant->weight_unit);
    }

    public function test_weight_with_an_empty_or_unknown_unit_cannot_be_saved(): void
    {
        foreach ([null, '', 'xyz'] as $unit) {
            $product = $this->singleVariantProduct(['weight_value' => 0, 'weight_unit' => $unit]);

            Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
                ->set('dimensions.weight_value', 300)
                ->call('save')
                ->assertHasErrors(['dimensions.weight_value']);

            $this->assertEquals(0, $product->variants()->first()->weight_value, 'unidad '.var_export($unit, true));
        }

        $this->assertSame('Elige la unidad de peso (kg, g o lbs) antes de guardar.', ProductWeightUnitExtension::message(''));
    }

    public function test_variant_page_also_rejects_a_length_unit(): void
    {
        $product = $this->singleVariantProduct(['weight_value' => 0, 'weight_unit' => 'mm']);
        $variant = $product->variants()->first();

        Livewire::test(ManageVariantShipping::class, ['record' => $variant->getRouteKey()])
            ->assertFormSet(['weight_unit' => 'mm'])
            ->fillForm(['weight_value' => 500])
            ->call('save')
            ->assertHasFormErrors(['weight_value']);

        $this->assertEquals(0, $variant->fresh()->weight_value);

        Livewire::test(ManageVariantShipping::class, ['record' => $variant->getRouteKey()])
            ->fillForm(['weight_value' => 500, 'weight_unit' => 'g'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('g', $variant->fresh()->weight_unit);
    }
}
