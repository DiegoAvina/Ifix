<?php

namespace Tests\Feature;

use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\EnviaTrackingEvent;
use App\Models\User;
use App\Services\Shipping\Envia\CustomerShipmentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Lunar\Models\Currency;
use Lunar\Models\Order;
use Tests\TestCase;

/**
 * Etapa 9 de Envia: bloque "Envío" en "Mis pedidos" y en el detalle del
 * pedido. Solo lee lo guardado por el rastreo; nunca consulta a Envia.
 */
class CustomerShipmentViewTest extends TestCase
{
    use RefreshDatabase;

    private int $orders = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Currency::factory()->create(['code' => 'MXN', 'default' => true, 'decimal_places' => 2]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function order(User $user, string $status = 'payment-received'): Order
    {
        return Order::factory()->create([
            'user_id' => $user->id,
            'status' => $status,
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'reference' => 'IFIX-C'.str_pad((string) ++$this->orders, 3, '0', STR_PAD_LEFT),
        ]);
    }

    private function shipment(Order $order, array $attributes = []): EnviaShipment
    {
        return EnviaShipment::query()->create([
            'order_id' => $order->id,
            'active_order_id' => $order->id,
            'status' => EnviaShipment::GENERATED,
            'carrier' => 'paquetexpress',
            'service' => 'ground_od',
            'option' => ['carrierDescription' => 'Paquetexpress', 'serviceDescription' => 'Ocurre - domicilio', 'totalPrice' => 24.36],
            'quoted_price' => 24.36,
            'total_price' => 24.36,
            'current_balance' => 975.64,
            'box' => ['name' => 'Caja secreta mediana'],
            'weight_kg' => 0.85,
            'origin' => [],
            'origin_branch' => ['code' => 'GDL01', 'name' => 'SUCURSAL INTERNA'],
            'destination' => [],
            'tracking_number' => '7000000001',
            'track_url' => 'https://envia.com/rastreo?label=7000000001',
            'sandbox' => false,
            'completed_at' => Carbon::parse('2026-12-13 16:00:00', 'UTC'),
            'events' => [['at' => now()->toIso8601String(), 'staff' => null, 'message' => 'Bitácora interna confidencial']],
            ...$attributes,
        ]);
    }

    private function event(EnviaShipment $shipment, string $status, string $at, ?string $location = null, string $result = EnviaTrackingEvent::APPLIED): void
    {
        EnviaTrackingEvent::query()->create([
            'event_key' => 'test:'.uniqid('', true),
            'envia_shipment_id' => $shipment->id,
            'tracking_number' => $shipment->tracking_number,
            'source' => EnviaTrackingEvent::WEBHOOK,
            'status' => $status,
            'status_description' => 'Package '.strtolower($status).' raw carrier text',
            'location' => $location,
            'occurred_at' => Carbon::parse($at, 'UTC'),
            'result' => $result,
        ]);
    }

    // ── Avance ──────────────────────────────────────────────────────────

    public function test_a_paid_order_without_label_shows_that_it_is_being_prepared(): void
    {
        $user = User::factory()->create();
        $this->order($user);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertSee('Envío')
            ->assertSee('Preparando tu pedido')
            ->assertSee('Aquí verás el número de guía')
            ->assertDontSee('Rastrear mi paquete');
    }

    public function test_the_shipment_shows_carrier_number_link_and_progress(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $shipment = $this->shipment($order, ['tracking_status' => 'Shipped']);
        $this->event($shipment, 'Picked Up', '2026-12-13 18:00:00', 'Guadalajara, MX');
        $this->event($shipment, 'Shipped', '2026-12-13 20:00:00', 'Zapopan, MX');

        $view = app(CustomerShipmentView::class)->forOrder($order);
        $this->assertSame('in_transit', $view['state']);
        $this->assertSame([true, true, false, false], array_column($view['steps'], 'done'));
        $this->assertSame('in_transit', collect($view['steps'])->firstWhere('current', true)['key']);
        // Hora del centro de México.
        $this->assertSame('12:00', $view['steps'][1]['at']->format('H:i'));
        $this->assertSame('Guadalajara, MX', $view['steps'][1]['location']);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertSee('Paquetexpress')
            ->assertSee('7000000001')
            ->assertSee('Rastrear mi paquete')
            ->assertSee('https://envia.com/rastreo?label=7000000001', false)
            ->assertSee('En camino')
            ->assertSee('Guadalajara, MX');
    }

    public function test_the_order_detail_shows_the_same_block(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'delivered');
        $shipment = $this->shipment($order, ['tracking_status' => 'Delivered', 'delivered_at' => Carbon::parse('2026-12-14 19:30:00', 'UTC')]);
        $this->event($shipment, 'Delivered', '2026-12-14 19:30:00', 'Guadalajara, MX');

        $view = app(CustomerShipmentView::class)->forOrder($order);
        $this->assertSame('delivered', $view['state']);
        // Un aviso perdido (recolección, reparto) no deja pasos vacíos.
        $this->assertSame([true, true, true, true], array_column($view['steps'], 'done'));

        $this->actingAs($user)->get(route('checkout.confirmation', $order->id))
            ->assertOk()
            ->assertSee('Rastrear mi paquete')
            ->assertSee('Entregado')
            ->assertSee('7000000001');
    }

    public function test_out_for_delivery_is_the_third_step(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $shipment = $this->shipment($order, ['tracking_status' => '1 delivery attempt']);
        $this->event($shipment, 'Out for Delivery', '2026-12-14 15:00:00');

        $view = app(CustomerShipmentView::class)->forOrder($order);

        $this->assertSame('out_for_delivery', $view['state']);
        $this->assertSame([true, true, true, false], array_column($view['steps'], 'done'));
    }

    public function test_internal_details_are_never_shown_to_the_customer(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $shipment = $this->shipment($order, ['tracking_status' => 'Shipped', 'tracking_review' => 'Nota interna para el equipo']);
        $this->event($shipment, 'Shipped', '2026-12-13 20:00:00');
        // Un intento fallido anterior.
        EnviaShipment::query()->create([
            'order_id' => $order->id, 'status' => EnviaShipment::FAILED, 'carrier' => 'dhl', 'service' => 'express',
            'option' => [], 'quoted_price' => 300, 'box' => [], 'weight_kg' => 1, 'origin' => [], 'destination' => [],
            'tracking_number' => '9999999999', 'error_message' => 'Error interno de DHL',
        ]);

        $response = $this->actingAs($user)->get('/mis-pedidos')->assertOk();

        foreach (['24.36', '975.64', 'Caja secreta', '0.85', 'GDL01', 'SUCURSAL INTERNA', 'Nota interna', 'Bitácora interna', 'raw carrier text', '9999999999', 'Error interno', 'Ocurre - domicilio'] as $secret) {
            $response->assertDontSee($secret);
        }
    }

    public function test_incidents_show_a_generic_message(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $shipment = $this->shipment($order, ['tracking_status' => 'Address error', 'tracking_review' => 'Envia reporta "Error en la dirección". Revisa el envío.']);
        $this->event($shipment, 'Picked Up', '2026-12-13 18:00:00');
        $this->event($shipment, 'Address error', '2026-12-14 15:00:00', null, EnviaTrackingEvent::REVIEW);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertSee('Revisando tu envío')
            ->assertSee(CustomerShipmentView::REVIEW_MESSAGE)
            ->assertDontSee('Error en la dirección')
            ->assertDontSee('Address error');
    }

    public function test_customers_never_see_other_customers_shipments(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $order = $this->order($owner, 'dispatched');
        $this->shipment($order, ['tracking_status' => 'Shipped']);

        $this->actingAs($other)->get('/mis-pedidos')->assertOk()->assertDontSee('7000000001');
        $this->actingAs($other)->get(route('checkout.confirmation', $order->id))->assertNotFound()->assertDontSee('7000000001');
    }

    public function test_sandbox_labels_are_hidden_outside_local(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['sandbox' => true, 'tracking_status' => 'Shipped']);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertDontSee('7000000001')
            ->assertDontSee('Guía de prueba');
    }

    public function test_sandbox_labels_are_marked_in_local(): void
    {
        $this->app['env'] = 'local';
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['sandbox' => true, 'tracking_status' => 'Shipped']);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertSee('7000000001')
            ->assertSee('Guía de prueba');
    }

    public function test_links_that_are_not_https_are_not_shown(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['track_url' => 'javascript:alert(1)', 'tracking_status' => 'Shipped']);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertSee('7000000001')
            ->assertDontSee('Rastrear mi paquete')
            ->assertDontSee('javascript:alert', false)
            ->assertSee('con tu número de guía');
    }

    public function test_unpaid_or_cancelled_orders_have_no_shipping_block(): void
    {
        $user = User::factory()->create();
        $this->order($user, 'awaiting-payment');
        $cancelled = $this->order($user, 'cancelled');
        $this->shipment($cancelled, ['tracking_status' => 'Shipped']);

        $view = app(CustomerShipmentView::class);
        $this->assertSame([], array_filter($view->forOrders(Order::all())));

        $this->actingAs($user)->get('/mis-pedidos')->assertOk()->assertDontSee('Preparando tu pedido')->assertDontSee('7000000001');
    }

    public function test_the_page_never_calls_envia(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['tracking_status' => 'Shipped']);

        $this->actingAs($user)->get('/mis-pedidos')->assertOk();
        $this->actingAs($user)->get(route('checkout.confirmation', $order->id))->assertOk();
        $this->actingAs($user)->getJson(route('orders.shipment', $order->id))->assertOk();

        Http::assertNothingSent();
    }

    // ── Actualización en vivo (escena 3D) ───────────────────────────────

    public function test_the_order_list_shows_a_progress_bar_without_the_3d_scene(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['tracking_status' => 'Shipped']);

        $this->actingAs($user)->get('/mis-pedidos')
            ->assertOk()
            ->assertSee('data-shipment-state="in_transit"', false)
            ->assertSee(e(route('orders.shipment', [$order->id, 'vista' => 'lista'])), false)
            ->assertSee('aria-label="Avance del envío"', false)
            ->assertSee('width: 25%', false)
            ->assertDontSee('data-shipment-scene', false);
    }

    public function test_the_order_detail_carries_the_3d_scene(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['tracking_status' => 'Shipped']);

        $this->actingAs($user)->get(route('checkout.confirmation', $order->id))
            ->assertOk()
            ->assertSee('data-shipment-state="in_transit"', false)
            ->assertSee('data-shipment-order="'.$order->id.'"', false)
            ->assertSee('data-shipment-url="'.route('orders.shipment', $order->id).'"', false)
            ->assertSee('data-shipment-scene', false);
    }

    public function test_the_list_variant_of_the_update_renders_the_progress_bar(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $this->shipment($order, ['tracking_status' => 'Shipped']);

        $steps = $this->actingAs($user)->getJson(route('orders.shipment', [$order->id, 'vista' => 'lista']))
            ->assertOk()
            ->json('steps');

        $this->assertStringContainsString('local_shipping', $steps);
        $this->assertStringContainsString('En camino', $steps);
    }

    public function test_the_owner_gets_the_current_shipment_state_rendered(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'dispatched');
        $shipment = $this->shipment($order, ['tracking_status' => 'Shipped']);
        $this->event($shipment, 'Shipped', '2026-12-13 20:00:00', 'Zapopan, MX');

        $response = $this->actingAs($user)->getJson(route('orders.shipment', $order->id))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('state', 'in_transit')
            ->assertJsonPath('headline', 'En camino');

        $this->assertStringContainsString('7000000001', $response->json('head'));
        $this->assertStringContainsString('Zapopan, MX', $response->json('steps'));
        // Nada interno: ni costos, ni caja, ni sucursal, ni bitácora.
        foreach (['24.36', 'Caja secreta', 'SUCURSAL INTERNA', 'Bitácora interna'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_other_customers_and_guests_cannot_poll_a_shipment(): void
    {
        $owner = User::factory()->create();
        $order = $this->order($owner, 'dispatched');
        $this->shipment($order, ['tracking_status' => 'Shipped']);

        $this->actingAs(User::factory()->create())->getJson(route('orders.shipment', $order->id))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson(route('orders.shipment', $order->id))->assertUnauthorized();
    }

    public function test_an_order_without_a_shipping_block_answers_not_found(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, 'awaiting-payment');

        $this->actingAs($user)->getJson(route('orders.shipment', $order->id))->assertNotFound();
    }
}
