<?php

namespace Tests\Feature;

use App\Exceptions\Shipping\EnviaException;
use App\Filament\Pages\EnviaSettingsPage;
use App\Filament\Resources\ShippingBoxResource;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\ShippingBox;
use App\Models\User;
use App\Services\Shipping\Envia\EnviaClient;
use App\Services\Shipping\Envia\EnviaRateService;
use App\Services\Shipping\Envia\OrderPackageWeight;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoProductsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Livewire\Livewire;
use Lunar\Admin\Filament\Resources\OrderResource;
use Lunar\Admin\Filament\Resources\OrderResource\Pages\ManageOrder;
use Lunar\Admin\Models\Staff;
use Lunar\DataTypes\ShippingOption;
use Lunar\Models\Country;
use Lunar\Models\Order;
use Lunar\Models\OrderAddress;
use Lunar\Models\OrderLine;
use Lunar\Models\ProductVariant;
use Tests\TestCase;

/**
 * Etapa 3 de Envia: cajas, configuración del remitente, peso del pedido,
 * cotización en paralelo, historial y botones del panel. Envia está
 * simulado: ninguna prueba sale a internet, genera guías ni gasta saldo.
 */
class EnviaQuoteTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $weighted;

    private ProductVariant $unweighted;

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
        ]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);

        [$this->weighted, $this->unweighted] = ProductVariant::query()->take(2)->get()->all();
        $this->weighted->update(['weight_value' => 500, 'weight_unit' => 'g']);
        $this->unweighted->update(['weight_value' => 0]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function order(bool $withUnweighted = false, array $attributes = []): Order
    {
        $order = Order::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => 'payment-received',
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'sub_total' => 30000,
            'shipping_total' => 14900,
            'tax_total' => 0,
            'total' => 44900,
            ...$attributes,
        ]);

        $line = fn (ProductVariant $variant, int $quantity, string $name) => OrderLine::factory()->create([
            'order_id' => $order->id,
            'purchasable_type' => ProductVariant::morphName(),
            'purchasable_id' => $variant->id,
            'type' => 'physical',
            'description' => $name,
            'quantity' => $quantity,
        ]);

        $line($this->weighted, 2, 'Cera líquida');

        if ($withUnweighted) {
            $line($this->unweighted, 1, 'Microfibra');
        }

        OrderLine::factory()->create([
            'order_id' => $order->id,
            'purchasable_type' => ShippingOption::class,
            'purchasable_id' => 1,
            'type' => 'shipping',
            'description' => 'Envío estándar',
            'identifier' => 'standard',
            'quantity' => 1,
        ]);

        OrderAddress::factory()->create([
            'order_id' => $order->id,
            'type' => 'shipping',
            'postcode' => '44720',
            'city' => 'Mexico',
            'country_id' => (Country::query()->first() ?? Country::factory()->create())->id,
        ]);

        return $order->fresh();
    }

    private function box(array $attributes = []): ShippingBox
    {
        return ShippingBox::query()->create([
            'name' => 'Mediana',
            'length_cm' => 30,
            'width_cm' => 20,
            'height_cm' => 15,
            'weight_kg' => 0.25,
            'active' => true,
            ...$attributes,
        ]);
    }

    private function settings(array $attributes = []): EnviaSetting
    {
        return EnviaSetting::query()->create([
            'carriers' => ['fedex', 'dhl', 'estafeta'],
            'package_content' => 'Productos para detallado automotriz',
            'handling_cost' => 20,
            'sender_postcode' => '44100',
            ...$attributes,
        ]);
    }

    private function staff(bool $admin = true): Staff
    {
        return Staff::query()->create([
            'first_name' => 'Admin', 'last_name' => 'IFIX', 'email' => 'admin'.uniqid().'@example.com',
            'password' => bcrypt('password'), 'admin' => $admin,
        ]);
    }

    private function geocode(string $city, string $state, string $code): array
    {
        return [[
            'zip_code' => '00000',
            'locality' => $city,
            'state' => ['name' => $state, 'code' => ['1digit' => null, '2digit' => $code, '3digit' => $code.'L']],
            'suburbs' => ['Centro', 'Americana'],
        ]];
    }

    private function rate(string $carrier, string $service, float $price, string $estimate = '2-3 días'): array
    {
        return [
            'carrier' => $carrier,
            'carrierDescription' => strtoupper($carrier),
            'service' => $service,
            'serviceDescription' => ucfirst($service),
            'deliveryEstimate' => $estimate,
            'deliveryDate' => ['date' => '2026-12-16'],
            'totalPrice' => $price,
            'currency' => 'MXN',
        ];
    }

    /**
     * Envia simulado: geocodes y /ship/rate/ según la paquetería del cuerpo.
     *
     * @param  array<string, array|int>  $rates  carrier => opciones (array) o código HTTP de error.
     */
    private function fakeEnvia(array $rates): void
    {
        Http::fake(function (Request $request) use ($rates) {
            $url = $request->url();

            if (str_contains($url, 'geocodes.envia.com/zipcode/MX/44720')) {
                return Http::response($this->geocode('Guadalajara', 'Jalisco', 'JA'));
            }

            if (str_contains($url, 'geocodes.envia.com/zipcode/MX/44100')) {
                return Http::response($this->geocode('Guadalajara', 'Jalisco', 'JA'));
            }

            if (str_contains($url, 'geocodes.envia.com/zipcode/MX/64000')) {
                return Http::response($this->geocode('Monterrey', 'Nuevo León', 'NL'));
            }

            if (str_contains($url, 'geocodes.envia.com/zipcode/MX/')) {
                return Http::response([]);
            }

            if ($url === 'https://api-test.envia.com/ship/rate/') {
                $result = $rates[$request['shipment']['carrier']] ?? [];

                // Casos especiales: sin conexión, sin "data", opciones sin precio.
                if ($result === 'timeout') {
                    return Http::failedConnection();
                }

                if ($result === 'no-data') {
                    return Http::response(['meta' => 'rate']);
                }

                if (is_int($result)) {
                    return Http::response(['meta' => 'error', 'error' => ['code' => $result, 'description' => 'Error', 'message' => 'Servicio no disponible']]);
                }

                return Http::response(['meta' => 'rate', 'data' => $result]);
            }

            if (str_starts_with($url, 'https://queries.test.envia.com/carrier')) {
                return Http::response(['data' => [['name' => 'fedex'], ['name' => 'dhl']]]);
            }

            return Http::response('inesperado: '.$url, 599);
        });
    }

    // ── Peso de los productos ──────────────────────────────────────────

    public function test_order_weight_uses_variant_weights_and_warns_about_defaults(): void
    {
        $weights = app(OrderPackageWeight::class);

        $complete = $weights->forOrder($this->order());
        $this->assertSame(1.0, $complete['kg']); // 2 × 500 g
        $this->assertSame([], $complete['missing']);
        $this->assertNull($weights->warning($complete));

        $partial = $weights->forOrder($this->order(withUnweighted: true));
        $this->assertSame(2.0, $partial['kg']); // + 1 kg por pieza (Ajustes de envío)
        $this->assertSame([['name' => 'Microfibra', 'quantity' => 1]], $partial['missing']);
        $this->assertStringContainsString('Sin peso capturado: Microfibra', $weights->warning($partial));
    }

    // ── Cliente: consultas en paralelo ─────────────────────────────────

    public function test_rate_many_returns_options_or_an_exception_per_carrier(): void
    {
        $this->fakeEnvia([
            'fedex' => [$this->rate('fedex', 'ground', 180)],
            'dhl' => 1125,
        ]);

        $results = app(EnviaClient::class)->rateMany([
            'fedex' => ['shipment' => ['carrier' => 'fedex', 'type' => 1]],
            'dhl' => ['shipment' => ['carrier' => 'dhl', 'type' => 1]],
        ]);

        $this->assertSame(180, $results['fedex'][0]['totalPrice']);
        $this->assertInstanceOf(EnviaException::class, $results['dhl']);
        $this->assertSame(1125, $results['dhl']->apiCode);
        Http::assertSentCount(2);
    }

    // ── Servicio de cotización ─────────────────────────────────────────

    public function test_quote_asks_every_carrier_and_saves_a_sorted_comparison(): void
    {
        $this->settings();
        $box = $this->box();
        $order = $this->order();
        $this->fakeEnvia([
            'fedex' => [$this->rate('fedex', 'express', 320, '1 día'), $this->rate('fedex', 'ground', 180), $this->rate('fedex', 'ground', 999)],
            'dhl' => [$this->rate('dhl', 'express', 150)],
            'estafeta' => [],
        ]);

        $quote = app(EnviaRateService::class)->quote($order, $box, 1.25, $staff = $this->staff());

        // Una petición por paquetería, con datos reales de caja y C.P.
        $sent = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/ship/rate/'));
        $this->assertCount(3, $sent);
        $payload = $sent->first()[0]->data();
        $this->assertSame(['postalCode' => '44100', 'city' => 'Guadalajara', 'state' => 'JA', 'country' => 'MX'], $payload['origin']);
        $this->assertSame(['postalCode' => '44720', 'city' => 'Guadalajara', 'state' => 'JA', 'country' => 'MX'], $payload['destination']);
        $this->assertSame([
            'type' => 'box',
            'content' => 'Productos para detallado automotriz',
            'amount' => 1,
            'weight' => 1.25,
            'weightUnit' => 'KG',
            'lengthUnit' => 'CM',
            'dimensions' => ['length' => 30.0, 'width' => 20.0, 'height' => 15.0],
        ], $payload['packages'][0]);
        $this->assertSame(['carrier' => 'fedex', 'type' => 1], $payload['shipment']);
        $this->assertSame('Bearer token-de-prueba', $sent->first()[0]->header('Authorization')[0]);

        // Nunca se generan guías.
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/ship/generate'));

        // Ordenadas por precio, sin el servicio repetido de FedEx.
        $this->assertEquals([150, 180, 320], array_column($quote->options, 'totalPrice'));
        $this->assertSame(['estafeta' => 'Sin cobertura o sin servicios para este paquete y destino.'], $quote->carrier_errors);

        $quote = $quote->fresh();
        $this->assertSame($order->id, $quote->order_id);
        $this->assertSame($staff->id, $quote->staff_id);
        $this->assertSame(150.0, $quote->cheapest_price);
        $this->assertSame(149.0, $quote->customer_paid);
        $this->assertSame(20.0, $quote->handling_cost);
        $this->assertSame('Mediana', $quote->box['name']);
        $this->assertSame('Mexico', $quote->destination['captured_city']);
        $this->assertTrue($quote->sandbox);
        $this->assertSame([], $quote->warnings);

        // Costo real = Envia + manejo; diferencia contra lo que pagó el cliente.
        $this->assertSame(170.0, $quote->realCost($quote->options[0]));
        $this->assertSame(-21.0, $quote->margin($quote->options[0]));
    }

    public function test_quote_warns_when_default_weights_or_low_weight_are_used(): void
    {
        $this->settings(['carriers' => ['fedex']]);
        $box = $this->box(['max_weight_kg' => 1]);
        $this->fakeEnvia(['fedex' => [$this->rate('fedex', 'ground', 180)]]);

        $quote = app(EnviaRateService::class)->quote($this->order(withUnweighted: true), $box, 1.5);

        $this->assertCount(3, $quote->warnings);
        $this->assertStringContainsString('Sin peso capturado: Microfibra', $quote->warnings[0]);
        $this->assertStringContainsString('menor que productos + caja (2.25 kg)', $quote->warnings[1]);
        $this->assertStringContainsString('más que el máximo de la caja', $quote->warnings[2]);
    }

    public function test_quote_refuses_incomplete_data_without_calling_envia(): void
    {
        $service = app(EnviaRateService::class);
        $box = $this->box();
        $this->fakeEnvia([]);

        $this->assertInvalid(fn () => $service->quote($this->order(), $box, 1), 'No hay paqueterías');

        $this->settings();
        $this->assertInvalid(fn () => $service->quote($this->order(), $box, 0), 'mayor a 0');

        $noPostcode = $this->order();
        $noPostcode->shippingAddress->update(['postcode' => '']);
        $this->assertInvalid(fn () => $service->quote($noPostcode->fresh(), $box, 1), 'código postal de 5 dígitos');

        $unknown = $this->order();
        $unknown->shippingAddress->update(['postcode' => '99999']);
        $this->assertInvalid(fn () => $service->quote($unknown->fresh(), $box, 1), 'no reconoce el C.P. de destino');

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/ship/'));
        $this->assertSame(0, EnviaQuote::query()->count());
    }

    public function test_quote_without_token_fails_and_saves_nothing(): void
    {
        config(['envia.token' => null]);
        $this->settings();
        $this->fakeEnvia([]);

        try {
            app(EnviaRateService::class)->quote($this->order(), $this->box(), 1);
            $this->fail('Se esperaba EnviaException.');
        } catch (EnviaException $e) {
            $this->assertSame(EnviaException::NOT_CONFIGURED, $e->reason);
        }

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/ship/'));
        $this->assertSame(0, EnviaQuote::query()->count());
    }

    public function test_quote_to_another_state_uses_its_official_state_code(): void
    {
        $this->settings(['carriers' => ['dhl']]);
        $order = $this->order();
        $order->shippingAddress->update(['postcode' => '64000', 'city' => 'MTY', 'state' => 'Nuevo Leon']);
        $this->fakeEnvia(['dhl' => [$this->rate('dhl', 'ground', 210)]]);

        $quote = app(EnviaRateService::class)->quote($order->fresh(), $this->box(), 1.25);

        $payload = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))->sole()[0]->data();
        $this->assertSame(['postalCode' => '64000', 'city' => 'Monterrey', 'state' => 'NL', 'country' => 'MX'], $payload['destination']);
        $this->assertSame('NL', $quote->destination['state']);
        $this->assertSame(['Centro', 'Americana'], $quote->destination['districts']);
    }

    public function test_origin_uses_the_official_city_and_state_of_the_postcode(): void
    {
        // Capturados a mano con otro formato: Envia recibe los oficiales.
        $this->settings(['carriers' => ['dhl'], 'sender_city' => 'guadalajara', 'sender_state' => 'jal']);
        $this->fakeEnvia(['dhl' => [$this->rate('dhl', 'ground', 210)]]);

        app(EnviaRateService::class)->quote($this->order(), $this->box(), 1.25);

        $payload = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))->sole()[0]->data();
        $this->assertSame(['postalCode' => '44100', 'city' => 'Guadalajara', 'state' => 'JA', 'country' => 'MX'], $payload['origin']);
    }

    public function test_each_box_and_weight_is_sent_as_is(): void
    {
        $this->settings(['carriers' => ['dhl']]);
        $order = $this->order();
        $small = $this->box(['name' => 'Chica', 'length_cm' => 20, 'width_cm' => 10, 'height_cm' => 10, 'weight_kg' => 0.1]);
        $large = $this->box(['name' => 'Grande', 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30, 'weight_kg' => 0.8]);
        $this->fakeEnvia(['dhl' => [$this->rate('dhl', 'ground', 210)]]);

        app(EnviaRateService::class)->quote($order, $small, 1.1);
        app(EnviaRateService::class)->quote($order, $large, 4.75);

        $packages = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))
            ->map(fn ($pair) => $pair[0]->data()['packages'][0])->values();

        $this->assertEquals(['length' => 20, 'width' => 10, 'height' => 10], $packages[0]['dimensions']);
        $this->assertSame(1.1, $packages[0]['weight']);
        $this->assertEquals(['length' => 50, 'width' => 40, 'height' => 30], $packages[1]['dimensions']);
        $this->assertSame(4.75, $packages[1]['weight']);
        $this->assertSame(['Chica', 'Grande'], EnviaQuote::query()->orderBy('id')->get()->map(fn ($q) => $q->box['name'])->all());
    }

    public function test_quote_keeps_billed_weight_drop_off_and_marks_quote_only_services(): void
    {
        $this->settings(['carriers' => ['estafeta'], 'quote_only_services' => ['estafeta:local']]);
        $rate = fn (string $service, float $price, array $extra = []) => $this->rate('estafeta', $service, $price) + $extra;
        $this->fakeEnvia(['estafeta' => [
            $rate('express', 180, [
                'serviceId' => 77,
                'dropOff' => 0,
                'dropOffDescription' => 'Door - Door',
                'packageDetails' => ['totalWeight' => 6, 'weightUnit' => 'KG', 'details' => [['appliedWeightType' => 'volumetric', 'weight' => 6]]],
            ]),
            $rate('ground', 150, ['dropOff' => 1, 'dropOffDescription' => 'Sucursal a puerta']), // documentado como solo cotización
            $rate('local', 120),  // aprendido de un 1172 anterior
        ]]);

        $quote = app(EnviaRateService::class)->quote($this->order(), $this->box(), 1.25);
        $options = collect($quote->options)->keyBy('service');

        $this->assertSame(77, $options['express']['serviceId']);
        $this->assertSame('Door - Door', $options['express']['dropOff']);
        // Código numérico de Envia (1 = sucursal de origen); sin él, null.
        $this->assertSame(0, $options['express']['dropOffType']);
        $this->assertSame(1, $options['ground']['dropOffType']);
        $this->assertNull($options['local']['dropOffType']);
        $this->assertEquals(6, $options['express']['billedWeight']);
        $this->assertSame('volumetric', $options['express']['billedWeightType']);
        $this->assertFalse($options['express']['quoteOnly']);
        $this->assertTrue($options['ground']['quoteOnly']);
        $this->assertTrue($options['local']['quoteOnly']);

        // El peso enviado es el capturado: el volumétrico lo calcula Envia.
        $this->assertSame(1.25, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))->sole()[0]->data()['packages'][0]['weight']);
    }

    public function test_connection_errors_and_incomplete_answers_only_affect_their_carrier(): void
    {
        $this->settings(['carriers' => ['dhl', 'estafeta', 'paquetexpress', 'ups', 'afimex']]);
        $this->fakeEnvia([
            'dhl' => [$this->rate('dhl', 'ground', 210)],
            'estafeta' => 'timeout',
            'paquetexpress' => 'no-data',
            'ups' => [['carrier' => 'ups', 'service' => 'ground', 'totalPrice' => null], ['carrier' => 'ups', 'totalPrice' => 99]],
            'afimex' => 1300,
        ]);

        $quote = app(EnviaRateService::class)->quote($this->order(), $this->box(), 1.25);

        $this->assertSame(['dhl'], array_column($quote->options, 'carrier'));
        $this->assertStringContainsString('no respondió a tiempo', $quote->carrier_errors['estafeta']);
        $this->assertStringContainsString('sin datos', $quote->carrier_errors['paquetexpress']);
        $this->assertSame('Envia respondió sin precio o sin servicio (respuesta incompleta).', $quote->carrier_errors['ups']);
        $this->assertStringContainsString('código 1300', $quote->carrier_errors['afimex']);
        // Una consulta por paquetería, sin reintentos (el simulador no registra la que falla por conexión).
        $this->assertSame(4, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))->count());
    }

    public function test_unknown_origin_postcode_is_refused(): void
    {
        $this->settings(['sender_postcode' => '99999', 'sender_city' => null, 'sender_state' => null]);
        $this->fakeEnvia([]);

        try {
            app(EnviaRateService::class)->quote($this->order(), $this->box(), 1.25);
            $this->fail('Se esperaba InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no reconoce el C.P. de origen (99999)', $e->getMessage());
        }

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/ship/'));
    }

    public function test_results_show_every_cost_separately(): void
    {
        $this->settings(['carriers' => ['dhl'], 'handling_cost' => 20]);
        $order = $this->order(withUnweighted: true);
        $this->box();
        $this->fakeEnvia(['dhl' => [$this->rate('dhl', 'ground', 150) + [
            'packageDetails' => ['totalWeight' => 3, 'details' => [['appliedWeightType' => 'volumetric']]],
        ]]]);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('envia_quote')
            ->assertSee('Total: 2.25 kg')
            ->assertSee('30 × 20 × 15 cm')
            ->callMountedAction()
            ->assertSee('Precio Envia')
            ->assertSee('Manejo')
            ->assertSee('Costo total')
            ->assertSee('$150.00')  // Envia
            ->assertSee('$20.00')   // manejo
            ->assertSee('$170.00')  // costo total
            ->assertSee('$149.00')  // pagó el cliente
            ->assertSee('−$21.00')  // diferencia
            ->assertSee('volumétrico');
    }

    // ── Panel: detalle del pedido ──────────────────────────────────────

    public function test_staff_quotes_from_the_order_and_sees_the_comparison(): void
    {
        $this->settings(['carriers' => ['fedex', 'dhl']]);
        $box = $this->box();
        $order = $this->order(withUnweighted: true);
        $this->fakeEnvia([
            'fedex' => [$this->rate('fedex', 'ground', 180)],
            'dhl' => [$this->rate('dhl', 'express', 150)],
        ]);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('envia_quote')
            ->assertActionHidden('envia_quote_results')
            ->mountAction('envia_quote')
            ->assertActionDataSet(['shipping_box_id' => $box->id, 'weight_kg' => 2.25])
            ->assertSee('Sin peso capturado: Microfibra')
            ->setActionData(['weight_kg' => 2.4])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionMounted('envia_quote_results')
            ->assertSee('DHL')
            ->assertSee('FEDEX')
            ->assertSee('$150.00')
            ->assertSee('$170.00')
            ->assertSee('Pruebas (precios no reales)');

        $this->assertSame(2.4, EnviaQuote::query()->sole()->weight_kg);

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('envia_quote_results');
    }

    public function test_panel_shows_why_a_quote_failed(): void
    {
        $this->box();
        $order = $this->order();
        $this->fakeEnvia([]);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('envia_quote')
            ->assertNotified('No se pudo cotizar')
            ->assertActionMounted('envia_quote');

        $this->assertSame(0, EnviaQuote::query()->count());
    }

    public function test_quote_button_needs_permission_and_a_shipping_address(): void
    {
        $order = $this->order();

        // Sin permiso de pedidos ni siquiera se abre el detalle.
        $this->actingAs($this->staff(admin: false), 'staff');
        $this->get(OrderResource::getUrl('order', ['record' => $order]))->assertForbidden();

        $this->actingAs($this->staff(), 'staff');
        $order->shippingAddress->delete();
        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('envia_quote');

        $cancelled = $this->order(attributes: ['status' => 'cancelled']);
        Livewire::test(ManageOrder::class, ['record' => $cancelled->getRouteKey()])
            ->assertActionHidden('envia_quote');
    }

    public function test_free_shipping_buttons_are_still_there(): void
    {
        $order = $this->order(attributes: ['status' => 'awaiting-payment', 'placed_at' => null]);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('free_shipping')
            ->assertActionVisible('envia_quote');
    }

    // ── Panel: cajas y configuración ───────────────────────────────────

    public function test_staff_manages_shipping_boxes(): void
    {
        $this->actingAs($this->staff(), 'staff');

        $this->get(ShippingBoxResource::getUrl('index'))->assertOk();

        Livewire::test(ShippingBoxResource\Pages\CreateShippingBox::class)
            ->fillForm(['name' => 'Chica', 'length_cm' => 20, 'width_cm' => 15, 'height_cm' => 10, 'weight_kg' => 0.1, 'active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $box = ShippingBox::query()->sole();
        $this->assertSame('Chica · 20 × 15 × 10 cm · 0.1 kg', $box->label());

        // Sin medidas no se guarda: nunca se cotiza con dimensiones inventadas.
        Livewire::test(ShippingBoxResource\Pages\CreateShippingBox::class)
            ->fillForm(['name' => 'Sin medidas', 'length_cm' => null, 'width_cm' => 15, 'height_cm' => 10, 'weight_kg' => 0])
            ->call('create')
            ->assertHasFormErrors(['length_cm' => 'required']);
    }

    public function test_settings_page_saves_sender_and_fills_city_and_state_from_the_postcode(): void
    {
        $this->fakeEnvia([]);
        $this->actingAs($this->staff(), 'staff');

        $this->get(EnviaSettingsPage::getUrl())->assertOk()->assertSee('Ambiente de PRUEBAS');

        Livewire::test(EnviaSettingsPage::class)
            ->fillForm([
                'carriers' => ['FedEx', 'dhl', 'fedex'],
                'package_content' => 'Ceras y pulimentos',
                'handling_cost' => 25,
                'sender_name' => 'Almacén IFIX',
                'sender_postcode' => '44100',
                'sender_city' => '',
                'sender_state' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Configuración de Envia guardada');

        $settings = EnviaSetting::current();
        $this->assertSame(['fedex', 'dhl'], $settings->carrierList());
        $this->assertSame(25.0, $settings->handling_cost);
        $this->assertSame('Guadalajara', $settings->sender_city);
        $this->assertSame('JA', $settings->sender_state);
        $this->assertContains('Teléfono', $settings->missingSenderFields());
    }

    public function test_carrier_ids_keep_the_case_envia_uses(): void
    {
        $settings = new EnviaSetting(['carriers' => ['amPm', ' noventa9Minutos ', 'AMPM', '']]);

        $this->assertSame(['amPm', 'noventa9Minutos'], $settings->carrierList());
    }

    public function test_settings_and_boxes_need_permission(): void
    {
        $this->actingAs($this->staff(admin: false), 'staff');

        $this->get(EnviaSettingsPage::getUrl())->assertForbidden();
        $this->get(ShippingBoxResource::getUrl('index'))->assertForbidden();
    }

    private function assertInvalid(callable $call, string $message): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("Se esperaba InvalidArgumentException ({$message}).");
    }
}
