<?php

namespace Tests\Feature;

use App\Console\Commands\EnviaSimulatedBoxes;
use App\Filament\Resources\ShippingBoxResource\Pages\ListShippingBoxes;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\ShippingBox;
use App\Services\Shipping\Envia\EnviaLabelService;
use App\Services\Shipping\Envia\PackageTrust;
use App\Services\Shipping\Envia\TestQuoteRunner;
use App\Services\Shipping\ShippingRateCalculator;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoProductsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;
use Lunar\Models\ProductVariant;
use Tests\TestCase;

/**
 * Cotizaciones de PRUEBA con datos estimados y cajas SIMULADAS: solo en
 * sandbox, sin pedidos, con el mismo flujo que la operación real (peso →
 * caja → cotización → criterio) y sin poder llegar nunca a una guía.
 * Envia simulado: ninguna prueba sale a internet.
 */
class EnviaTestQuoteTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $bottle;

    private ProductVariant $tin;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Sleep::fake();

        config([
            'envia.token' => 'token-de-prueba',
            'envia.base_url' => 'https://api-test.envia.com',
            'envia.queries_url' => 'https://queries.test.envia.com',
            'envia.geocodes_url' => 'https://geocodes.envia.com',
            'envia.labels_enabled' => true,
            'envia.auto_prepare' => false,
        ]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);

        [$this->bottle, $this->tin] = ProductVariant::query()->orderBy('id')->take(2)->get()->all();

        // Igual que deja productos:pesos: peso en g y medidas en cm, estimados.
        $this->bottle->update(['weight_value' => 1110, 'weight_unit' => 'g', 'length_value' => 8, 'width_value' => 8, 'height_value' => 27, 'length_unit' => 'cm', 'width_unit' => 'cm', 'height_unit' => 'cm']);
        $this->tin->update(['weight_value' => 280, 'weight_unit' => 'g', 'length_value' => 9.5, 'width_value' => 9.5, 'height_value' => 5, 'length_unit' => 'cm', 'width_unit' => 'cm', 'height_unit' => 'cm']);

        config(['product_weights' => [
            $this->bottle->sku => ['grams' => 1110, 'dimensions' => [8, 8, 27], 'status' => 'estimado'],
            $this->tin->sku => ['grams' => 280, 'dimensions' => [9.5, 9.5, 5], 'status' => 'por_verificar'],
        ]]);

        EnviaSetting::query()->create([
            'carriers' => ['dhl', 'estafeta', 'paquetexpress'],
            'handling_cost' => 20,
            'sender_postcode' => '44100',
            'sender_name' => 'IFIX', 'sender_phone' => '3312345678', 'sender_street' => 'Calle 1', 'sender_number' => '10', 'sender_district' => 'Centro',
        ]);
    }

    private function rate(string $carrier, string $service, float $price, string $estimate, string $dropOff = 'Puerta a puerta'): array
    {
        return [
            'carrier' => $carrier, 'carrierDescription' => ucfirst($carrier),
            'service' => $service, 'serviceDescription' => ucfirst($service),
            'dropOffDescription' => $dropOff, 'deliveryEstimate' => $estimate,
            'totalPrice' => $price, 'currency' => 'MXN',
            'packageDetails' => ['totalWeight' => 2, 'details' => [['appliedWeightType' => 'volumetric']]],
        ];
    }

    private function fakeEnvia(): void
    {
        $rates = [
            'dhl' => [$this->rate('dhl', 'ground', 301.84, '2-4 días')],
            'estafeta' => [$this->rate('estafeta', 'express', 177.72, '1 día'), $this->rate('estafeta', 'local', 124.72, '1-2 días')],
            'paquetexpress' => [$this->rate('paquetexpress', 'ground_od', 91.60, '1-3 días', 'Sucursal a puerta')],
        ];

        Http::fake(function (Request $request) use ($rates) {
            $url = $request->url();

            if (preg_match('#geocodes\.envia\.com/zipcode/MX/(44720|44100)$#', $url)) {
                return Http::response([['locality' => 'Guadalajara', 'state' => ['name' => 'Jalisco', 'code' => ['2digit' => 'JA']], 'suburbs' => ['Centro']]]);
            }

            if ($url === 'https://api-test.envia.com/ship/rate/') {
                return Http::response(['meta' => 'rate', 'data' => $rates[$request['shipment']['carrier']] ?? []]);
            }

            return Http::response('inesperado: '.$url, 599);
        });
    }

    private function simulatedBoxes(): void
    {
        $this->artisan('envia:cajas-simuladas')->assertSuccessful();
    }

    private function rateRequests(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))->count();
    }

    // ── Cajas simuladas ─────────────────────────────────────────────────

    public function test_simulated_boxes_command_creates_three_marked_boxes_once(): void
    {
        $real = ShippingBox::query()->create(['name' => 'Real', 'length_cm' => 20, 'width_cm' => 10, 'height_cm' => 10, 'weight_kg' => 0.003, 'max_weight_kg' => 0.135, 'active' => true]);

        $this->artisan('envia:cajas-simuladas', ['--simular' => true])->expectsOutputToContain('Simulación: no se creó nada.')->assertSuccessful();
        $this->assertSame(0, ShippingBox::query()->where('is_test', true)->count());

        $this->simulatedBoxes();
        $this->artisan('envia:cajas-simuladas')->expectsOutputToContain('0 cajas simuladas creadas.')->assertSuccessful();

        $simulated = ShippingBox::query()->where('is_test', true)->orderBy('position')->get();
        $this->assertSame(['Chica (propuesta)', 'Mediana (propuesta)', 'Grande (propuesta)'], $simulated->pluck('name')->all());
        $this->assertSame(count(EnviaSimulatedBoxes::BOXES), $simulated->count());
        $this->assertStringStartsWith('SIMULADA · Chica (propuesta) · 22 × 15 × 10 cm', $simulated[0]->label());
        $this->assertTrue($simulated[0]->snapshot()['is_test']);

        // La caja real no cambia.
        $this->assertSame(
            ['name' => 'Real', 'max_weight_kg' => 0.135, 'is_test' => false],
            $real->fresh()->only(['name', 'max_weight_kg', 'is_test']),
        );
    }

    public function test_panel_marks_simulated_boxes(): void
    {
        $this->actingAs(Staff::query()->create(['first_name' => 'Diego', 'last_name' => 'IFIX', 'email' => 'staff@example.com', 'password' => bcrypt('x'), 'admin' => true]), 'staff');
        $this->simulatedBoxes();
        ShippingBox::query()->create(['name' => 'Real', 'length_cm' => 20, 'width_cm' => 10, 'height_cm' => 10, 'weight_kg' => 0.1, 'max_weight_kg' => 2, 'active' => true]);

        Livewire::test(ListShippingBoxes::class)
            ->assertSee('SIMULADA')
            ->assertSee('Real')
            ->filterTable('is_test', false)
            ->assertCanSeeTableRecords(ShippingBox::query()->real()->get())
            ->assertCanNotSeeTableRecords(ShippingBox::query()->where('is_test', true)->get());
    }

    // ── Cotización de prueba ────────────────────────────────────────────

    public function test_test_quote_selects_box_compares_carriers_and_records_costs(): void
    {
        $this->fakeEnvia();
        $this->simulatedBoxes();

        $this->artisan('envia:cotizar-prueba', ['--sku' => [$this->bottle->sku.':2', $this->tin->sku], '--cp' => ['44720']])
            ->expectsOutputToContain('COTIZACIÓN DE PRUEBA')
            ->expectsOutputToContain('Listo para cotización de prueba · SIMULADA · Mediana (propuesta)')
            ->assertSuccessful();

        $quote = EnviaQuote::query()->sole();

        // Registro: prueba, sin pedido, datos estimados, caja simulada.
        $this->assertSame(EnviaQuote::PURPOSE_TEST, $quote->purpose);
        $this->assertNull($quote->order_id);
        $this->assertSame(PackageTrust::ESTIMATED, $quote->data_trust);
        $this->assertTrue($quote->boxIsSimulated());
        $this->assertTrue($quote->sandbox);
        $this->assertSame([
            ['sku' => $this->bottle->sku, 'quantity' => 2],
            ['sku' => $this->tin->sku, 'quantity' => 1],
        ], collect($quote->scenario['items'])->map(fn ($i) => ['sku' => $i['sku'], 'quantity' => $i['quantity']])->all());

        // Caja: la chica no aguanta el peso (y sus 22 cm no alcanzan para botellas de 27); la mediana sí.
        $decision = $quote->decision;
        $this->assertStringStartsWith('SIMULADA · Mediana (propuesta)', $decision['box']);
        $why = collect($decision['boxes'])->mapWithKeys(fn ($b) => [explode(' · ', $b['box'])[1] => $b['why']]);
        $this->assertSame('soporta 2 kg y el paquete pesa 2.65 kg', $why['Chica (propuesta)']);
        $this->assertNull($why['Mediana (propuesta)']);
        // Paquete: 2 × 1.11 + 0.28 + 0.30 de caja.
        $this->assertEqualsWithDelta(2.8, $quote->weight_kg, 0.0001);

        // Comparación de paqueterías con el criterio del panel (más barata).
        $this->assertSame('cheapest', $decision['strategy']);
        // Paquetexpress "Sucursal a puerta" ($91.60) exige sucursal de origen: se descarta con su motivo.
        $this->assertSame('estafeta', $decision['selected_option']['carrier']);
        $this->assertSame('local', $decision['selected_option']['service']);
        $this->assertStringContainsString('sucursal de origen', collect($decision['excluded'])->firstWhere('price', 91.6)['why']);
        $this->assertCount(3, $decision['candidates']);
        $this->assertSame(3, $this->rateRequests());

        // Costos: Envia + manejo contra lo que cobraría el checkout.
        $charge = app(ShippingRateCalculator::class)->quote('44720', $decision['checkout']['subtotal'], 2.5)->total;
        $this->assertEquals($charge, $decision['checkout']['charge']);
        $this->assertEquals(124.72, $decision['costs']['envia']);
        $this->assertEquals(144.72, $decision['costs']['real_cost']);
        $this->assertEquals(round($charge - 144.72, 2), $decision['costs']['margin']);
        $this->assertEquals($charge, $quote->customer_paid);

        // Nunca se generó nada.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/ship/generate'));
        $this->assertSame(0, EnviaShipment::query()->count());
    }

    public function test_strategy_can_be_tried_without_changing_the_panel(): void
    {
        $this->fakeEnvia();
        $this->simulatedBoxes();

        $result = app(TestQuoteRunner::class)->run([$this->tin->sku => 1], '44720', strategy: 'fastest');

        $this->assertSame('fastest', $result['selection']['strategy']);
        $this->assertSame('express', $result['selection']['selected_option']['service']);
        $this->assertSame('Chica (propuesta)', explode(' · ', $result['selection']['box'])[1]);
        $this->assertSame('cheapest', EnviaSetting::current()->fresh()->selection_strategy);
    }

    public function test_test_quotes_can_never_buy_a_label(): void
    {
        $this->fakeEnvia();
        $this->simulatedBoxes();

        $quote = app(TestQuoteRunner::class)->run([$this->bottle->sku => 1], '44720')['quote'];

        $this->assertSame('Es una cotización de prueba: nunca sirve para comprar una guía.', $quote->labelBlocker());
        // Aunque se le asigne un pedido, no cuenta como vigente para comprar.
        $order = Order::factory()->create(['currency_code' => 'MXN', 'compare_currency_code' => 'MXN']);
        $quote->forceFill(['order_id' => $order->id])->save();
        $this->assertFalse(app(EnviaLabelService::class)->validQuotes($order)->contains('id', $quote->id));

        try {
            app(EnviaLabelService::class)->generate($order, $quote, 0, [], Staff::query()->create(['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com', 'password' => bcrypt('x'), 'admin' => true]));
            $this->fail('Se esperaba el rechazo.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cotización de prueba', $e->getMessage());
        }

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/ship/generate'));
        $this->assertSame(0, EnviaShipment::query()->count());
    }

    public function test_only_runs_against_the_sandbox(): void
    {
        $this->fakeEnvia();
        $this->simulatedBoxes();
        config(['envia.base_url' => 'https://api.envia.com']);

        $this->artisan('envia:cotizar-prueba', ['--sku' => [$this->tin->sku]])
            ->expectsOutputToContain('solo se hacen en el sandbox')
            ->assertFailed();

        Http::assertNothingSent();
        $this->assertSame(0, EnviaQuote::query()->count());
    }

    public function test_missing_data_is_never_invented(): void
    {
        $this->fakeEnvia();
        $this->simulatedBoxes();
        $this->tin->update(['weight_value' => 0]);

        $missing = app(TestQuoteRunner::class)->run([$this->tin->sku => 1], '44720');
        $this->assertSame(TestQuoteRunner::NOT_READY, $missing['readiness']);
        $this->assertStringContainsString('Sin peso capturado', $missing['reasons'][0]);

        $unknown = app(TestQuoteRunner::class)->run(['NO-EXISTE' => 1], '44720');
        $this->assertSame('SKU no encontrados: NO-EXISTE.', $unknown['reasons'][0]);

        $this->assertSame(0, $this->rateRequests());
        $this->assertSame(0, EnviaQuote::query()->count());
    }

    public function test_without_boxes_the_test_does_not_quote(): void
    {
        $this->fakeEnvia();

        $result = app(TestQuoteRunner::class)->run([$this->tin->sku => 1], '44720');

        $this->assertSame(TestQuoteRunner::NOT_READY, $result['readiness']);
        $this->assertStringContainsString('No hay cajas activas (reales ni simuladas)', $result['reasons'][0]);
        $this->assertSame(0, $this->rateRequests());
    }

    public function test_batch_runs_are_capped(): void
    {
        $this->fakeEnvia();
        $this->simulatedBoxes();

        $this->artisan('envia:cotizar-prueba', ['--todos-los-sku' => true, '--cp' => ['44720', '44100'], '--max' => 3])
            ->expectsOutputToContain('4 escenarios × C.P.; solo se corren los primeros 3')
            ->assertSuccessful();

        $this->assertSame(3, EnviaQuote::query()->where('purpose', EnviaQuote::PURPOSE_TEST)->count());
        $this->assertSame(9, $this->rateRequests()); // 3 escenarios × 3 paqueterías
    }
}
