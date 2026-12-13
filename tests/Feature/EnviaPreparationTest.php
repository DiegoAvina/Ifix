<?php

namespace Tests\Feature;

use App\Data\Payment\PaymentResultData;
use App\Exceptions\Shipping\EnviaException;
use App\Filament\Pages\EnviaSettingsPage;
use App\Jobs\PrepareEnviaShipment;
use App\Models\Shipping\EnviaPreparation;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\ShippingBox;
use App\Models\User;
use App\Services\Payment\MercadoPagoService;
use App\Services\Payment\PaymentWebhookService;
use App\Services\Shipping\Envia\OrderShippingOverview;
use App\Services\Shipping\Envia\PackageTrust;
use App\Services\Shipping\Envia\ShipmentPreparer;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoProductsSeeder;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Lunar\Admin\Filament\Resources\OrderResource\Pages\ManageOrder;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Country;
use Lunar\Models\Order;
use Lunar\Models\OrderAddress;
use Lunar\Models\OrderLine;
use Lunar\Models\ProductVariant;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Etapa 5: al confirmarse el pago se prepara el envío (caja, cotización y
 * paquetería según el criterio del panel) en la cola, sin comprar guías.
 * Envia simulado: ninguna prueba sale a internet.
 */
class EnviaPreparationTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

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
            // Cada prueba decide si quiere el disparo automático.
            'envia.auto_prepare' => false,
        ]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);

        $this->variant = ProductVariant::query()->firstOrFail();
        $this->variant->update(['weight_value' => 400, 'weight_unit' => 'g', 'stock' => 10, 'backorder' => 0, 'purchasable' => 'in_stock']);

        EnviaSetting::query()->create([
            'carriers' => ['dhl', 'estafeta', 'paquetexpress'],
            'handling_cost' => 20,
            'sender_postcode' => '44100',
        ]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    /**
     * Pedido sin pagar con 2 piezas de 400 g; $attributes['status'] lo cambia
     * DESPUÉS de crear líneas y dirección (como pasa en la tienda).
     */
    private function order(string $status = 'payment-received', ?ProductVariant $variant = null): Order
    {
        $order = Order::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => 'awaiting-payment',
            'placed_at' => null,
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'sub_total' => 30000,
            'shipping_total' => 14900,
            'tax_total' => 0,
            'total' => 44900,
        ]);

        OrderLine::factory()->create([
            'order_id' => $order->id,
            'purchasable_type' => ProductVariant::morphName(),
            'purchasable_id' => ($variant ?? $this->variant)->id,
            'type' => 'physical',
            'description' => 'Cera líquida',
            'quantity' => 2,
        ]);

        OrderAddress::factory()->create([
            'order_id' => $order->id,
            'type' => 'shipping',
            'postcode' => '44720',
            'city' => 'Guadalajara',
            'country_id' => (Country::query()->first() ?? Country::factory()->create())->id,
        ]);

        if ($status !== 'awaiting-payment') {
            $order->update(['status' => $status, 'placed_at' => now()]);
        }

        return $order->fresh();
    }

    private function box(array $attributes = []): ShippingBox
    {
        return ShippingBox::query()->create([
            'name' => 'Mediana',
            'length_cm' => 30,
            'width_cm' => 20,
            'height_cm' => 15,
            'weight_kg' => 0.2,
            'max_weight_kg' => 5,
            'active' => true,
            ...$attributes,
        ]);
    }

    private function staff(): Staff
    {
        return Staff::query()->create([
            'first_name' => 'Diego', 'last_name' => 'IFIX', 'email' => 'staff'.uniqid().'@example.com',
            'password' => bcrypt('password'), 'admin' => true,
        ]);
    }

    private function rate(string $carrier, string $service, float $price, string $estimate, ?string $date = null, ?string $dropOff = 'Puerta a puerta'): array
    {
        return [
            'carrier' => $carrier,
            'carrierDescription' => ucfirst($carrier),
            'service' => $service,
            'serviceDescription' => ucfirst($service),
            'dropOffDescription' => $dropOff,
            'deliveryEstimate' => $estimate,
            'deliveryDate' => $date ? ['date' => $date] : null,
            'totalPrice' => $price,
            'currency' => 'MXN',
        ];
    }

    /**
     * Tarifas como las del sandbox real (13/12/2026), simplificadas.
     */
    private function fakeEnvia(?array $rates = null): void
    {
        $rates ??= [
            'dhl' => [$this->rate('dhl', 'ground', 301.84, '2-4 días')],
            'estafeta' => [
                $this->rate('estafeta', 'local', 124.72, '1-2 días'),
                $this->rate('estafeta', 'ground', 110.00, '2-3 días'), // solo cotiza (documentado)
                $this->rate('estafeta', 'express', 177.72, '1 día'),
            ],
            'paquetexpress' => [
                $this->rate('paquetexpress', 'ground_do', 13.92, '1-2 días', dropOff: 'Puerta a sucursal'),
                $this->rate('paquetexpress', 'ground_od', 11.60, '1-2 días', dropOff: 'Sucursal a puerta'),
            ],
        ];

        Http::fake(function (Request $request) use ($rates) {
            $url = $request->url();

            if (preg_match('#geocodes\.envia\.com/zipcode/MX/(44720|44100)$#', $url)) {
                return Http::response([[
                    'locality' => 'Guadalajara',
                    'state' => ['name' => 'Jalisco', 'code' => ['2digit' => 'JA']],
                    'suburbs' => ['Centro'],
                ]]);
            }

            if (str_contains($url, 'geocodes.envia.com/zipcode/MX/')) {
                return Http::response([]);
            }

            if ($url === 'https://api-test.envia.com/ship/rate/') {
                $result = $rates[$request['shipment']['carrier']] ?? [];

                return is_int($result)
                    ? Http::response('Authentication error.', $result)
                    : Http::response(['meta' => 'rate', 'data' => $result]);
            }

            return Http::response('inesperado: '.$url, 599);
        });
    }

    private function prepare(Order $order, bool $force = false): EnviaPreparation
    {
        return app(ShipmentPreparer::class)->prepare($order, $force);
    }

    private function rateRequests(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/rate/'))->count();
    }

    // ── Disparo al confirmarse el pago ─────────────────────────────────

    public function test_paid_order_queues_the_preparation_once(): void
    {
        config(['envia.auto_prepare' => true]);
        Queue::fake();

        $order = $this->order('awaiting-payment');
        Queue::assertNothingPushed();

        $order->update(['status' => 'payment-received']);
        $order->update(['notes' => 'otro cambio']);       // sin cambio de estado
        $order->update(['status' => 'dispatched']);        // otro estado

        Queue::assertPushed(PrepareEnviaShipment::class, 1);
        Queue::assertPushed(PrepareEnviaShipment::class, fn ($job) => $job->orderId === $order->id);
        $this->assertInstanceOf(ShouldBeUnique::class, new PrepareEnviaShipment($order->id));
        $this->assertSame((string) $order->id, (new PrepareEnviaShipment($order->id))->uniqueId());
    }

    public function test_switches_turn_the_automatic_preparation_off(): void
    {
        Queue::fake();

        // Apagado en el .env (como en phpunit.xml).
        $this->order();
        Queue::assertNothingPushed();

        // Encendido en el .env pero apagado en el panel.
        config(['envia.auto_prepare' => true]);
        EnviaSetting::query()->first()->update(['auto_prepare' => false]);
        $this->order();
        Queue::assertNothingPushed();
    }

    public function test_a_rolled_back_payment_prepares_nothing(): void
    {
        config(['envia.auto_prepare' => true]);
        $this->fakeEnvia();
        $this->box();
        $order = $this->order('awaiting-payment');

        try {
            DB::transaction(function () use ($order) {
                $order->update(['status' => 'payment-received']);

                throw new \RuntimeException('falla después de marcar pagado');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, EnviaPreparation::query()->count());
        Http::assertNothingSent();
    }

    public function test_mercado_pago_payment_prepares_the_shipment_without_changing_the_payment_flow(): void
    {
        config(['envia.auto_prepare' => true]);
        Mail::fake();
        $this->fakeEnvia();
        $this->box();
        $order = $this->order('awaiting-payment');

        $this->mock(MercadoPagoService::class, function (MockInterface $mock) use ($order): void {
            $mock->shouldReceive('verifyWebhookSignature');
            $mock->shouldReceive('findPayment')->andReturn(new PaymentResultData(
                providerPaymentId: '9001',
                status: 'approved',
                statusDetail: null,
                amount: 449.00,
                currency: 'MXN',
                externalReference: PaymentWebhookService::buildExternalReference($order->id),
            ));
        });

        app(PaymentWebhookService::class)->handle('payment', '9001', 'firma', 'req', []);

        $this->assertSame('payment-received', $order->fresh()->status);
        $preparation = EnviaPreparation::query()->sole();
        $this->assertSame($order->id, $preparation->order_id);
        $this->assertSame(EnviaPreparation::READY, $preparation->status);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/ship/generate'));
        $this->assertSame(0, EnviaShipment::query()->count());
    }

    // ── Preparación ────────────────────────────────────────────────────

    public function test_cheapest_contractable_option_delivered_to_the_door_is_selected(): void
    {
        $this->fakeEnvia();
        $box = $this->box();
        $order = $this->order();

        $preparation = $this->prepare($order);

        $this->assertSame(EnviaPreparation::READY, $preparation->status);
        $this->assertSame('cheapest', $preparation->strategy);
        $this->assertSame($box->id, $preparation->shipping_box_id);
        $this->assertSame(1.0, $preparation->weight_kg); // 2 × 400 g + 200 g de caja
        // $11.60 "Sucursal a puerta" exige sucursal de origen (IFIX no tiene): gana Estafeta puerta a puerta.
        $this->assertSame('estafeta', $preparation->selected_option['carrier']);
        $this->assertSame('local', $preparation->selected_option['service']);
        $this->assertNotNull($preparation->prepared_at);

        // La cotización queda en el historial y apunta a la opción elegida.
        $quote = EnviaQuote::query()->findOrFail($preparation->envia_quote_id);
        $this->assertSame($quote->options[$preparation->selected_index], $preparation->selected_option);
        $this->assertSame(1.0, $quote->weight_kg);

        // Registro de la decisión: por qué se descartó cada una.
        $excluded = collect($preparation->decision['excluded'])->keyBy(fn ($c) => $c['carrier'].':'.$c['service']);
        $this->assertSame('solo cotiza (Envia no deja comprar la guía)', $excluded['Estafeta:Ground']['why']);
        $this->assertStringContainsString('sucursal', $excluded['Paquetexpress:Ground_do']['why']);
        $this->assertSame('Requiere llevar el paquete a una sucursal y IFIX no tiene sucursal de origen configurada para esta paquetería.', $excluded['Paquetexpress:Ground_od']['why']);
        $this->assertSame(3, $this->rateRequests());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/ship/generate'));
    }

    public function test_customer_branch_pickup_is_only_considered_when_allowed(): void
    {
        // "Puerta a sucursal" ($13.92): el cliente recoge. Sin ground_od, gana si se permite.
        $rates = [
            'dhl' => [$this->rate('dhl', 'ground', 301.84, '2-4 días')],
            'estafeta' => [$this->rate('estafeta', 'local', 124.72, '1-2 días')],
            'paquetexpress' => [$this->rate('paquetexpress', 'ground_do', 13.92, '1-2 días', dropOff: 'Puerta a sucursal')],
        ];
        $this->fakeEnvia($rates);
        $this->box();

        $this->assertSame('estafeta', $this->prepare($this->order())->selected_option['carrier']);

        EnviaSetting::query()->first()->update(['exclude_branch_delivery' => false]);
        $allowed = $this->prepare($this->order());
        $this->assertSame('paquetexpress', $allowed->selected_option['carrier']);
        $this->assertSame('ground_do', $allowed->selected_option['service']);
    }

    public function test_fastest_and_balanced_strategies(): void
    {
        $this->fakeEnvia([
            'dhl' => [$this->rate('dhl', 'express', 300, '1 día')],
            'estafeta' => [$this->rate('estafeta', 'local', 120, '3-4 días')],
            'paquetexpress' => [$this->rate('paquetexpress', 'ground', 150, '2 días')],
        ]);
        $this->box();
        $settings = EnviaSetting::query()->first();

        $settings->update(['selection_strategy' => 'fastest']);
        $this->assertSame('dhl', $this->prepare($this->order())->selected_option['carrier']);

        // Precio: 120 (0), 150 (0.17), 300 (1); días: 4 (1), 2 (0.33), 1 (0).
        $settings->update(['selection_strategy' => 'balanced']);
        $balanced = $this->prepare($this->order());
        $this->assertSame('paquetexpress', $balanced->selected_option['carrier']);
        $this->assertSame('balanced', $balanced->strategy);

        $settings->update(['selection_strategy' => 'cheapest']);
        $this->assertSame('estafeta', $this->prepare($this->order())->selected_option['carrier']);
    }

    public function test_excluded_services_and_max_price_send_the_order_to_review(): void
    {
        $this->fakeEnvia();
        $this->box();
        EnviaSetting::query()->first()->update([
            'excluded_services' => ['estafeta:local', 'paquetexpress'],
            'max_label_price' => 150,
        ]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_REVIEW, $preparation->status);
        $this->assertSame(['Ninguna opción cumple los criterios (ver descartadas).'], $preparation->review_reasons);
        $this->assertNull($preparation->selected_option);
        $whys = collect($preparation->decision['excluded'])->pluck('why');
        $this->assertContains('excluido en el panel', $whys);
        $this->assertContains('precio arriba del máximo por guía ($150.00)', $whys);
        $this->assertNotNull($preparation->envia_quote_id); // la cotización sí queda para el personal
    }

    public function test_products_without_weight_go_to_review_without_calling_envia(): void
    {
        $this->fakeEnvia();
        $this->box();
        $variant = ProductVariant::query()->whereKeyNot($this->variant->id)->firstOrFail();
        $variant->update(['weight_value' => 0]);

        $preparation = $this->prepare($this->order(variant: $variant));

        $this->assertSame(EnviaPreparation::NEEDS_REVIEW, $preparation->status);
        $this->assertStringContainsString('Productos sin peso capturado: Cera líquida (×2)', $preparation->review_reasons[0]);
        $this->assertStringContainsString('No se usa el peso por omisión', $preparation->review_reasons[0]);
        $this->assertNull($preparation->envia_quote_id);
        Http::assertNothingSent();
    }

    public function test_smallest_box_that_holds_the_weight_is_chosen(): void
    {
        $this->fakeEnvia();
        $this->box(['name' => 'Grande', 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30, 'max_weight_kg' => 20]);
        $this->box(['name' => 'Chica', 'length_cm' => 15, 'width_cm' => 10, 'height_cm' => 10, 'max_weight_kg' => 0.5]);
        $this->box(['name' => 'Sin máximo', 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 10, 'max_weight_kg' => null]);
        $this->box(['name' => 'Mediana', 'length_cm' => 25, 'width_cm' => 20, 'height_cm' => 15, 'max_weight_kg' => 3]);

        $preparation = $this->prepare($this->order());

        $this->assertSame('Mediana', $preparation->box->name);
        $why = collect($preparation->decision['boxes'])->mapWithKeys(fn ($b) => [explode(' · ', $b['box'])[0] => $b['why']]);
        $this->assertSame('soporta 0.5 kg y el paquete pesa 1 kg', $why['Chica']);
        $this->assertSame('sin peso máximo capturado', $why['Sin máximo']);
    }

    public function test_no_suitable_box_goes_to_review_without_calling_envia(): void
    {
        $this->fakeEnvia();
        $this->box(['max_weight_kg' => 0.5]);
        $this->box(['name' => 'Sin dato', 'max_weight_kg' => null]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_REVIEW, $preparation->status);
        $this->assertStringContainsString('Ninguna caja soporta el paquete', $preparation->review_reasons[0]);
        Http::assertNothingSent();
    }

    public function test_invalid_destination_postcode_goes_to_review(): void
    {
        $this->fakeEnvia();
        $this->box();
        $order = $this->order();
        $order->shippingAddress->update(['postcode' => '99999']);

        $preparation = $this->prepare($order->fresh());

        $this->assertSame(EnviaPreparation::NEEDS_REVIEW, $preparation->status);
        $this->assertStringContainsString('no reconoce el C.P. de destino (99999)', $preparation->review_reasons[0]);
        $this->assertSame(0, $this->rateRequests());
    }

    public function test_unpaid_or_cancelled_orders_are_skipped(): void
    {
        $this->fakeEnvia();
        $this->box();

        $this->assertSame(EnviaPreparation::SKIPPED, $this->prepare($this->order('awaiting-payment'))->status);
        $cancelled = $this->prepare($this->order('cancelled'));
        $this->assertSame(EnviaPreparation::SKIPPED, $cancelled->status);
        $this->assertStringContainsString('no está pagado (estado: cancelled)', $cancelled->review_reasons[0]);
        Http::assertNothingSent();
    }

    public function test_preparation_is_not_repeated_unless_forced(): void
    {
        $this->fakeEnvia();
        $this->box();
        $order = $this->order();

        $first = $this->prepare($order);
        $this->prepare($order);
        (new PrepareEnviaShipment($order->id))->handle(app(ShipmentPreparer::class));

        $this->assertSame(3, $this->rateRequests()); // una sola cotización (3 paqueterías)
        $this->assertSame(1, EnviaPreparation::query()->count());
        $this->assertSame(1, EnviaQuote::query()->count());

        $forced = $this->prepare($order, force: true);
        $this->assertSame(6, $this->rateRequests());
        $this->assertSame(2, $forced->runs);
        $this->assertNotSame($first->envia_quote_id, $forced->envia_quote_id);
    }

    public function test_a_preparation_in_progress_is_not_duplicated(): void
    {
        $this->fakeEnvia();
        $this->box();
        $order = $this->order();
        EnviaPreparation::query()->create(['order_id' => $order->id, 'status' => EnviaPreparation::QUOTING]);

        $this->prepare($order, force: true);

        Http::assertNothingSent();
    }

    public function test_envia_auth_error_marks_failed_and_lets_the_queue_retry(): void
    {
        $this->fakeEnvia(['dhl' => 401, 'estafeta' => 401, 'paquetexpress' => 401]);
        $this->box();

        try {
            $this->prepare($this->order());
            $this->fail('Se esperaba EnviaException.');
        } catch (EnviaException $e) {
            $this->assertSame(EnviaException::UNAUTHORIZED, $e->reason);
        }

        $preparation = EnviaPreparation::query()->sole();
        $this->assertSame(EnviaPreparation::FAILED, $preparation->status);
        $this->assertStringContainsString('rechazó el token', $preparation->error_message);
    }

    public function test_backfill_command_queues_only_paid_orders_without_preparation(): void
    {
        config(['envia.auto_prepare' => true]);
        $this->box();
        $this->fakeEnvia();
        $prepared = $this->order();  // se prepara al pagarse (cola síncrona)
        config(['envia.auto_prepare' => false]);
        $missing = $this->order();   // el aviso "se perdió"
        $this->order('awaiting-payment');
        config(['envia.auto_prepare' => true]);

        Queue::fake();
        $this->artisan('envia:preparar --pendientes')->expectsOutput('Pedidos en cola: 1')->assertSuccessful();

        Queue::assertPushed(PrepareEnviaShipment::class, 1);
        Queue::assertPushed(PrepareEnviaShipment::class, fn ($job) => $job->orderId === $missing->id);
        $this->assertTrue(EnviaPreparation::query()->where('order_id', $prepared->id)->exists());
    }

    public function test_prepare_command_for_one_order(): void
    {
        $this->fakeEnvia();
        $this->box();
        $order = $this->order();

        $this->artisan("envia:preparar {$order->id}")
            ->expectsOutput("Pedido {$order->reference}: Listo para generar guía")
            ->expectsOutput('  Elegida: Estafeta · Local · $124.72')
            ->assertSuccessful();
    }

    // ── Panel ──────────────────────────────────────────────────────────

    public function test_panel_shows_the_decision_and_can_prepare_again(): void
    {
        $this->fakeEnvia();
        $this->box();
        $order = $this->order();
        $this->prepare($order);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Qué sigue')
            ->assertSee('Todo listo: compra la guía')
            ->assertSee('Estafeta · Local · $124.72')
            ->assertSee("mountAction('envia_label')", false)
            ->mountAction('envia_preparation')
            ->assertSee('Menor precio')
            ->assertSee('Cajas evaluadas')
            ->assertSee('Descartada: solo cotiza')
            ->callMountedAction()
            ->assertNotified('Preparación: Listo para generar guía');

        $this->assertSame(2, EnviaPreparation::query()->sole()->runs);
    }

    public function test_shipping_block_says_what_comes_next_at_each_step(): void
    {
        $overview = app(OrderShippingOverview::class);
        $current = fn (array $o) => collect($o['steps'])->firstWhere(fn ($s) => in_array($s['state'], ['current', 'problem']))['label'] ?? null;

        // Sin pagar: nada que hacer todavía.
        $unpaid = $overview->forOrder($this->order('awaiting-payment'), null, null);
        $this->assertSame('Esperando el pago', $unpaid['next']['title']);
        $this->assertNull($unpaid['next']['action']);

        // Pagado sin preparar: botón "Preparar envío".
        $order = $this->order();
        $paid = $overview->forOrder($order, null, null);
        $this->assertSame('envia_preparation', $paid['next']['action']);
        $this->assertSame('Paquetería elegida', $current($paid));

        // Guía comprada, sin recolectar: imprimir y entregar.
        $shipment = new EnviaShipment([
            'status' => EnviaShipment::GENERATED, 'carrier' => 'estafeta', 'service' => 'local',
            'tracking_number' => '7700112233', 'quoted_price' => 124.72, 'tracking_status' => 'Created',
        ]);
        $generated = $overview->forOrder($order, null, $shipment);
        $this->assertSame('Imprime la etiqueta y entrega el paquete', $generated['next']['title']);
        $this->assertSame('Entregado a la paquetería', $current($generated));
        $this->assertSame('7700112233', $generated['facts'][0]['value']);

        // En tránsito: no hay nada que hacer.
        $shipment->tracking_status = 'Shipped';
        $this->assertSame('En camino', $overview->forOrder($order, null, $shipment)['next']['title']);

        // Entregado: todos los pasos hechos.
        $shipment->tracking_status = 'Delivered';
        $delivered = $overview->forOrder($order, null, $shipment);
        $this->assertSame('Entregado', $delivered['next']['title']);
        $this->assertSame(['done'], array_values(array_unique(array_column($delivered['steps'], 'state'))));
    }

    public function test_shipping_block_lists_what_is_missing_with_its_fix_buttons(): void
    {
        $this->fakeEnvia();
        $order = $this->order();                     // sin cajas: no se puede preparar
        $preparation = $this->prepare($order);
        $this->actingAs($this->staff(), 'staff');

        $this->assertNotSame(EnviaPreparation::READY, $preparation->status);

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Qué falta')
            ->assertSee('Revisar cajas de envío')
            ->assertSee("mountAction('envia_preparation')", false)
            ->assertActionVisible('envia_quote')
            ->assertActionVisible('envia_preparation');
    }

    public function test_label_form_preselects_the_prepared_option(): void
    {
        EnviaSetting::switchLabels(true, null);
        EnviaSetting::query()->first()->update([
            'sender_name' => 'IFIX', 'sender_phone' => '3312345678', 'sender_email' => 'envios@example.com',
            'sender_street' => 'Av. Vallarta', 'sender_number' => '100', 'sender_district' => 'Centro',
            'sender_city' => 'Guadalajara', 'sender_state' => 'JA',
        ]);
        $this->fakeEnvia();
        $this->box();
        $order = $this->order();
        $preparation = $this->prepare($order);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('envia_label')
            ->assertActionDataSet(['option' => (string) $preparation->selected_index]);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/ship/generate'));
    }

    public function test_settings_page_saves_the_selection_criteria(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $this->fakeEnvia();

        Livewire::test(EnviaSettingsPage::class)
            ->fillForm([
                'carriers' => ['dhl'],
                'package_content' => 'Ceras',
                'handling_cost' => 0,
                'auto_prepare' => false,
                'selection_strategy' => 'balanced',
                'exclude_branch_delivery' => false,
                'exclude_branch_pickup' => false,
                'max_label_price' => 250,
                'notify_customers' => true,
                'excluded_services' => ['UPS', 'paquetexpress:ground_do', 'ups'],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = EnviaSetting::current();
        $this->assertFalse($settings->auto_prepare);
        $this->assertSame('balanced', $settings->selection_strategy);
        $this->assertFalse($settings->exclude_branch_delivery);
        $this->assertFalse($settings->exclude_branch_pickup);
        $this->assertTrue($settings->notify_customers);
        // La preferencia apagada no habilita servicios sin sucursal de origen configurada.
        $this->assertNotNull($settings->branchPickupBlocker(['carrier' => 'paquetexpress', 'service' => 'ground_od', 'dropOff' => 'Sucursal a puerta']));
        $this->assertSame(250.0, $settings->max_label_price);
        $this->assertSame(['ups', 'paquetexpress:ground_do'], $settings->excluded_services);
    }

    // ── Unidades de peso ────────────────────────────────────────────────

    /**
     * @return array<string, array{0: ?string, 1: string}>
     */
    public static function invalidUnits(): array
    {
        return [
            'longitud (mm, el valor por omisión de Lunar)' => ['mm', "unidad 'mm' es de longitud, no de masa"],
            'unidad vacía' => ['', 'unidad de peso vacía'],
            'unidad nula' => [null, 'unidad de peso vacía'],
            'unidad desconocida' => ['xyz', "unidad de peso 'xyz' desconocida"],
        ];
    }

    #[DataProvider('invalidUnits')]
    public function test_invalid_weight_unit_goes_to_review_without_calling_envia(?string $unit, string $reason): void
    {
        $this->fakeEnvia();
        $this->box();
        // 550 con unidad inválida: nunca debe leerse como 550 kg.
        $this->variant->update(['weight_value' => 550, 'weight_unit' => $unit]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_REVIEW, $preparation->status);
        $this->assertStringContainsString('Unidad de peso inválida: Cera líquida (×2)', $preparation->review_reasons[0]);
        $this->assertStringContainsString($reason, $preparation->review_reasons[0]);
        $this->assertSame($reason, $preparation->decision['invalid_weights'][0]['reason']);
        // No sumó 1100 kg: usó el peso por pieza (1 kg) solo como referencia.
        $this->assertEquals(2.0, $preparation->decision['products_kg']);
        $this->assertNull($preparation->envia_quote_id);
        Http::assertNothingSent();
    }

    public function test_valid_kilograms_follow_the_normal_flow(): void
    {
        $this->fakeEnvia();
        $this->box();
        $this->variant->update(['weight_value' => 0.4, 'weight_unit' => 'kg']);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::READY, $preparation->status);
        $this->assertSame(1.0, $preparation->weight_kg); // 2 × 0.4 kg + 0.2 kg de caja
        $this->assertSame([], $preparation->decision['invalid_weights']);
    }

    public function test_estimated_weight_requires_physical_verification_without_quoting(): void
    {
        $this->fakeEnvia();
        $this->box();
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'estimado']]]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_VERIFICATION, $preparation->status);
        $this->assertSame('Requiere verificación física', $preparation->statusLabel());
        $this->assertSame(PackageTrust::ESTIMATED, $preparation->data_trust);
        $this->assertStringStartsWith('Pesos y medidas estimados, no verificados: Cera líquida (×2) [estimado]', $preparation->review_reasons[0]);
        $this->assertStringContainsString('envia:cotizar-prueba', $preparation->review_reasons[0]);
        $this->assertSame('estimado', $preparation->decision['estimated_weights'][0]['status']);
        // Un dato estimado nunca entra a una cotización real.
        $this->assertNull($preparation->envia_quote_id);
        $this->assertNull($preparation->selected_option);
        Http::assertNothingSent();
    }

    public function test_weight_pending_verification_also_requires_physical_verification(): void
    {
        $this->fakeEnvia();
        $this->box();
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'por_verificar']]]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_VERIFICATION, $preparation->status);
        $this->assertStringContainsString('[por verificar]', $preparation->review_reasons[0]);
        Http::assertNothingSent();
    }

    public function test_verification_is_not_repeated_unless_forced(): void
    {
        $this->fakeEnvia();
        $this->box();
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'estimado']]]);
        $order = $this->order();

        $this->assertSame(1, $this->prepare($order)->runs);
        $this->assertSame(1, $this->prepare($order)->runs);

        // Ya verificado: el personal pide prepararlo de nuevo.
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'verificado']]]);
        $again = $this->prepare($order, force: true);
        $this->assertSame(EnviaPreparation::READY, $again->status);
        $this->assertSame(2, $again->runs);
    }

    public function test_verified_or_recaptured_weights_are_treated_as_real(): void
    {
        $this->fakeEnvia();
        $this->box();

        // Verificado en el catálogo.
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'verificado']]]);
        $ready = $this->prepare($this->order());
        $this->assertSame(EnviaPreparation::READY, $ready->status);
        $this->assertSame(PackageTrust::VERIFIED, $ready->data_trust);
        $this->assertSame(PackageTrust::VERIFIED, $ready->quote->data_trust);

        // Estimado en el catálogo, pero el personal capturó otro peso en el panel.
        config(['product_weights' => [$this->variant->sku => ['grams' => 380, 'status' => 'estimado']]]);
        $this->assertSame(EnviaPreparation::READY, $this->prepare($this->order())->status);
    }

    // ── Cajas simuladas y medidas ───────────────────────────────────────

    public function test_simulated_boxes_are_never_used_for_real_orders(): void
    {
        $this->fakeEnvia();
        $this->box(['name' => 'Supuesta', 'is_test' => true]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_REVIEW, $preparation->status);
        $this->assertStringContainsString('No hay cajas reales activas', $preparation->review_reasons[0]);
        $this->assertSame(PackageTrust::INCOMPLETE, $preparation->data_trust);
        Http::assertNothingSent();

        // Con una caja real, se usa la real aunque la simulada sea más chica.
        $real = $this->box(['name' => 'Real', 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 20]);
        $preparation = $this->prepare($this->order());
        $this->assertSame(EnviaPreparation::READY, $preparation->status);
        $this->assertSame($real->id, $preparation->shipping_box_id);
        $this->assertFalse($preparation->quote->boxIsSimulated());
    }

    public function test_estimated_data_without_real_boxes_lists_both_for_verification(): void
    {
        $this->fakeEnvia();
        $this->box(['name' => 'Supuesta', 'is_test' => true]);
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'estimado']]]);

        $preparation = $this->prepare($this->order());

        $this->assertSame(EnviaPreparation::NEEDS_VERIFICATION, $preparation->status);
        $this->assertCount(2, $preparation->review_reasons);
        $this->assertStringContainsString('No hay cajas reales activas', $preparation->review_reasons[1]);
        Http::assertNothingSent();
    }

    public function test_box_must_fit_the_product_dimensions(): void
    {
        $this->fakeEnvia();
        // Botella de 1 L parada: 27 cm de alto.
        $this->variant->update(['length_value' => 8, 'width_value' => 8, 'height_value' => 27, 'length_unit' => 'cm', 'width_unit' => 'cm', 'height_unit' => 'cm']);
        $this->box(['name' => 'Chica', 'length_cm' => 22, 'width_cm' => 15, 'height_cm' => 10, 'max_weight_kg' => 2]);
        $this->box(['name' => 'Mediana', 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 15, 'max_weight_kg' => 5]);

        $preparation = $this->prepare($this->order());

        $this->assertSame('Mediana', $preparation->box->name);
        $why = collect($preparation->decision['boxes'])->mapWithKeys(fn ($b) => [explode(' · ', $b['box'])[0] => $b['why']]);
        $this->assertSame('un producto (27 × 8 × 8 cm) no cabe en 22 × 15 × 10 cm', $why['Chica']);
        $this->assertEquals(['volume_cm3' => 3456, 'sides_cm' => [27, 8, 8]], $preparation->decision['products_size']);
    }

    public function test_box_must_have_room_for_the_volume_of_all_products(): void
    {
        $this->fakeEnvia();
        // 2 piezas de 20 × 10 × 10 = 4,000 cm³; una caja de 4,500 cm³ solo admite 3,600 (80 %).
        $this->variant->update(['length_value' => 20, 'width_value' => 10, 'height_value' => 10, 'length_unit' => 'cm', 'width_unit' => 'cm', 'height_unit' => 'cm']);
        $this->box(['name' => 'Justa', 'length_cm' => 30, 'width_cm' => 15, 'height_cm' => 10, 'max_weight_kg' => 5]);
        $this->box(['name' => 'Holgada', 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 15, 'max_weight_kg' => 5]);

        $preparation = $this->prepare($this->order());

        $this->assertSame('Holgada', $preparation->box->name);
        $why = collect($preparation->decision['boxes'])->mapWithKeys(fn ($b) => [explode(' · ', $b['box'])[0] => $b['why']]);
        $this->assertStringContainsString('los productos ocupan 4000 cm³ y caben 3600 cm³', $why['Justa']);
    }

    public function test_every_product_of_the_real_catalog_requires_physical_verification(): void
    {
        $this->fakeEnvia();
        $this->box(['max_weight_kg' => 10]);
        $entries = require config_path('product_weights.php');
        $this->assertCount(26, $entries);

        foreach ($entries as $sku => $entry) {
            // La variante queda exactamente como la deja productos:pesos.
            [$l, $w, $h] = $entry['dimensions'];
            $this->variant->update([
                'sku' => $sku,
                'weight_value' => $entry['grams'], 'weight_unit' => 'g',
                'length_value' => $l, 'width_value' => $w, 'height_value' => $h,
                'length_unit' => 'cm', 'width_unit' => 'cm', 'height_unit' => 'cm',
            ]);

            $preparation = $this->prepare($this->order());

            $this->assertSame(EnviaPreparation::NEEDS_VERIFICATION, $preparation->status, $sku);
            $this->assertStringStartsWith('Pesos y medidas estimados, no verificados', $preparation->review_reasons[0], $sku);
            $this->assertSame($entry['status'], $preparation->decision['estimated_weights'][0]['status'], $sku);
            $this->assertSame(PackageTrust::ESTIMATED, $preparation->data_trust, $sku);
        }

        $this->assertSame(0, EnviaPreparation::query()->where('status', EnviaPreparation::READY)->count());
        // Ni siquiera se cotiza: los estimados solo van a cotizaciones de prueba.
        Http::assertNothingSent();
        $this->assertSame(0, EnviaShipment::query()->count());
    }
}
