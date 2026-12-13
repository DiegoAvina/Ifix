<?php

namespace Tests\Feature;

use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\EnviaTrackingEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Lunar\Models\Currency;
use Lunar\Models\Order;
use Tests\TestCase;

/**
 * Etapa 7 de Envia: webhook de rastreo firmado (tracking.simple), reglas
 * de estado, "Entregado" y consulta de respaldo. Envia está simulado.
 */
class EnviaTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const TOKEN = 'token-de-prueba-secreto';

    private int $orders = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Currency::factory()->create(['code' => 'MXN', 'default' => true, 'decimal_places' => 2]);

        config([
            'envia.token' => self::TOKEN,
            'envia.base_url' => 'https://api-test.envia.com',
            'envia.webhook_secret' => self::SECRET,
        ]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function shipment(string $tracking = '7000000001', string $orderStatus = 'payment-received', array $attributes = []): EnviaShipment
    {
        $order = Order::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => $orderStatus,
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'reference' => 'IFIX-T'.str_pad((string) ++$this->orders, 3, '0', STR_PAD_LEFT),
        ]);

        return EnviaShipment::query()->create([
            'order_id' => $order->id,
            'active_order_id' => $order->id,
            'status' => EnviaShipment::GENERATED,
            'carrier' => 'paquetexpress',
            'service' => 'ground_od',
            'option' => [],
            'quoted_price' => 120,
            'box' => ['name' => 'Chica'],
            'weight_kg' => 1,
            'origin' => [],
            'destination' => [],
            'tracking_number' => $tracking,
            'sandbox' => true,
            ...$attributes,
        ]);
    }

    private function body(string $status = 'Delivered', string $tracking = '7000000001', string $createdAt = '2026-12-13T18:00:00.000Z'): string
    {
        return json_encode([
            'type' => 'tracking.simple',
            'created_at' => $createdAt,
            'data' => [
                'shipment_id' => 98765,
                'trackingNumber' => $tracking,
                'carrier_name' => 'Paquetexpress',
                'status' => $status,
                'status_description' => 'Package '.strtolower($status),
                'location' => 'Guadalajara, MX',
            ],
        ]);
    }

    /**
     * Firma como lo hace Envia: HMAC-SHA256 de "<timestamp>.<evento>.<cuerpo>".
     */
    private function send(string $body, array $overrides = [], ?string $secret = null): TestResponse
    {
        $timestamp = (string) ($overrides['timestamp'] ?? now()->getTimestampMs());
        $event = $overrides['event'] ?? 'tracking.simple';
        $signature = 'v1='.hash_hmac('sha256', $timestamp.'.'.$event.'.'.$body, $secret ?? self::SECRET);

        $headers = array_filter([
            'X-Webhook-Event' => $event,
            'X-Webhook-Version' => '2025-09-01',
            'X-Webhook-Id' => $overrides['id'] ?? 'shu-98765-'.md5($body),
            'X-Webhook-Timestamp' => $timestamp,
            'X-Webhook-Signature' => $overrides['signature'] ?? $signature,
            'Authorization' => $overrides['authorization'] ?? 'Bearer '.self::SECRET,
            'Content-Type' => 'application/json',
        ], fn ($value) => $value !== false);

        return $this->call('POST', '/webhooks/envia', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function trackResponse(array $items): array
    {
        return ['meta' => 'generaltrack', 'data' => $items];
    }

    // ── Webhook: firma ──────────────────────────────────────────────────

    public function test_a_signed_delivery_marks_the_shipment_and_the_order_delivered(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Delivered'))->assertOk()->assertJson(['received' => true, 'duplicate' => false]);

        $shipment->refresh();
        $this->assertSame('Delivered', $shipment->tracking_status);
        $this->assertSame('2026-12-13 18:00:00', $shipment->delivered_at->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($shipment->tracking_review);
        $this->assertSame('delivered', $shipment->order->fresh()->status);

        $event = EnviaTrackingEvent::query()->sole();
        $this->assertSame(EnviaTrackingEvent::APPLIED, $event->result);
        $this->assertSame(EnviaTrackingEvent::WEBHOOK, $event->source);
        $this->assertSame('Guadalajara, MX', $event->location);
        $this->assertSame($shipment->id, $event->envia_shipment_id);
    }

    public function test_requests_without_a_valid_signature_are_rejected_and_not_stored(): void
    {
        $shipment = $this->shipment();
        $body = $this->body('Delivered');

        // Lo que manda el botón "Probar" de Envia: sin X-Webhook-Signature.
        $this->send($body, ['signature' => false])->assertStatus(401);
        // Firmado con otro secreto.
        $this->send($body, [], str_repeat('f', 64))->assertStatus(401);
        // Cuerpo alterado después de firmar.
        $timestamp = (string) now()->getTimestampMs();
        $this->send(str_replace('7000000001', '7000000002', $body), [
            'timestamp' => $timestamp,
            'signature' => 'v1='.hash_hmac('sha256', $timestamp.'.tracking.simple.'.$body, self::SECRET),
        ])->assertStatus(401);
        // Evento distinto del firmado.
        $this->send($body, ['signature' => 'v1='.hash_hmac('sha256', $timestamp.'.surcharge.'.$body, self::SECRET), 'timestamp' => $timestamp])->assertStatus(401);
        // Autorización con otro secreto.
        $this->send($body, ['authorization' => 'Bearer otro'])->assertStatus(401);

        $this->assertSame(0, EnviaTrackingEvent::query()->count());
        $this->assertNull($shipment->fresh()->tracking_status);
        $this->assertSame('payment-received', $shipment->order->fresh()->status);
    }

    public function test_expired_or_future_timestamps_are_rejected(): void
    {
        $this->shipment();

        $this->send($this->body(), ['timestamp' => now()->subMinutes(11)->getTimestampMs()])->assertStatus(401);
        $this->send($this->body(), ['timestamp' => now()->addMinutes(11)->getTimestampMs()])->assertStatus(401);
        $this->send($this->body(), ['timestamp' => 'ayer'])->assertStatus(401);
        // Dentro de la vigencia (Envia reintenta con la hora original).
        $this->send($this->body(), ['timestamp' => now()->subMinutes(5)->getTimestampMs()])->assertOk();

        $this->assertSame(1, EnviaTrackingEvent::query()->count());
    }

    public function test_without_a_configured_secret_everything_is_refused(): void
    {
        config(['envia.webhook_secret' => null]);
        $shipment = $this->shipment();

        $this->send($this->body())->assertStatus(503);

        $this->assertSame(0, EnviaTrackingEvent::query()->count());
        $this->assertNull($shipment->fresh()->tracking_status);
    }

    public function test_the_signature_is_accepted_without_the_bearer_header(): void
    {
        $this->shipment();

        $this->send($this->body('Shipped'), ['authorization' => false])->assertOk();

        $this->assertSame(1, EnviaTrackingEvent::query()->count());
    }

    public function test_logs_never_include_the_secret_or_the_signature(): void
    {
        $logs = [];
        Log::listen(function (MessageLogged $log) use (&$logs) {
            $logs[] = $log->message.' '.json_encode($log->context);
        });
        $this->shipment();

        $this->send($this->body(), ['signature' => 'v1=deadbeef'])->assertStatus(401);
        $this->send($this->body('Shipped'))->assertOk();

        $text = implode("\n", $logs);
        $this->assertStringContainsString('envia.webhook.rejected', $text);
        $this->assertStringNotContainsString(self::SECRET, $text);
        $this->assertStringNotContainsString('deadbeef', $text);
        $this->assertStringNotContainsString('7000000001', $text);
    }

    // ── Webhook: reglas de estado ───────────────────────────────────────

    public function test_retries_with_the_same_webhook_id_are_processed_once(): void
    {
        $shipment = $this->shipment();
        $body = $this->body('Shipped');

        $this->send($body, ['id' => 'shu-98765-2'])->assertOk()->assertJson(['duplicate' => false]);
        $this->send($body, ['id' => 'shu-98765-2'])->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, EnviaTrackingEvent::query()->count());
        // Una sola entrada de rastreo (más la nota de que no se avisó al cliente: sandbox).
        $this->assertCount(1, collect($shipment->fresh()->events)->filter(fn (array $e) => str_starts_with($e['message'], 'Rastreo:')));
    }

    public function test_a_late_older_notice_does_not_move_the_status_back(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Out for Delivery', createdAt: '2026-12-13T16:00:00.000Z'))->assertOk();
        $this->send($this->body('Shipped', createdAt: '2026-12-13T10:00:00.000Z'))->assertOk();

        $this->assertSame('Out for Delivery', $shipment->fresh()->tracking_status);
        $this->assertSame(EnviaTrackingEvent::OLD, EnviaTrackingEvent::query()->where('status', 'Shipped')->sole()->result);
    }

    public function test_nothing_replaces_delivered(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Delivered', createdAt: '2026-12-13T16:00:00.000Z'))->assertOk();
        $this->send($this->body('Returned', createdAt: '2026-12-13T20:00:00.000Z'))->assertOk();

        $shipment->refresh();
        $this->assertSame('Delivered', $shipment->tracking_status);
        $this->assertSame('delivered', $shipment->order->fresh()->status);
        $this->assertSame(EnviaTrackingEvent::OLD, EnviaTrackingEvent::query()->where('status', 'Returned')->sole()->result);
    }

    public function test_pickup_marks_the_order_dispatched_without_sending_emails(): void
    {
        Mail::fake();
        Queue::fake();
        $shipment = $this->shipment();

        // Guía creada o en ruta de recolección: la paquetería aún no tiene el paquete.
        $this->send($this->body('Created', createdAt: '2026-12-13T08:00:00.000Z'))->assertOk();
        $this->send($this->body('Out for Pickup', createdAt: '2026-12-13T09:00:00.000Z'))->assertOk();
        $this->assertSame('payment-received', $shipment->order->fresh()->status);

        foreach (['Picked Up' => '10', 'Shipped' => '12', 'Out for Delivery' => '14'] as $status => $hour) {
            $this->send($this->body($status, createdAt: "2026-12-13T{$hour}:00:00.000Z"))->assertOk();
            $this->assertSame('dispatched', $shipment->order->fresh()->status);
        }

        $this->assertSame('Out for Delivery', $shipment->fresh()->tracking_status);
        $this->assertNull($shipment->fresh()->delivered_at);
        $this->assertNull($shipment->fresh()->tracking_review);
        $this->assertSame(5, EnviaTrackingEvent::query()->where('result', EnviaTrackingEvent::APPLIED)->count());

        $this->send($this->body('Delivered', createdAt: '2026-12-13T18:00:00.000Z'))->assertOk();
        $this->assertSame('delivered', $shipment->order->fresh()->status);

        // Guía de pruebas (sandbox): no se escribe al cliente (etapa 8) ni se re-prepara el envío.
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_a_missed_pickup_notice_is_covered_by_the_next_transit_status(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Shipped'))->assertOk();

        $this->assertSame('dispatched', $shipment->order->fresh()->status);
    }

    public function test_pickup_of_an_order_that_is_not_paid_goes_to_review(): void
    {
        $shipment = $this->shipment(orderStatus: 'payment-review');

        $this->send($this->body('Picked Up'))->assertOk();

        $this->assertSame('payment-review', $shipment->order->fresh()->status);
        $this->assertStringContainsString('no se cambió', $shipment->fresh()->tracking_review);
        $this->assertSame(EnviaTrackingEvent::REVIEW, EnviaTrackingEvent::query()->sole()->result);
    }

    public function test_a_late_pickup_notice_does_not_undo_a_delivery(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Delivered', createdAt: '2026-12-13T18:00:00.000Z'))->assertOk();
        $this->send($this->body('Picked Up', createdAt: '2026-12-13T10:00:00.000Z'))->assertOk();

        $this->assertSame('delivered', $shipment->order->fresh()->status);
    }

    public function test_alert_and_undocumented_statuses_go_to_review_without_touching_the_order(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Address error', createdAt: '2026-12-13T10:00:00.000Z'))->assertOk();
        $this->assertStringContainsString('Error en la dirección', $shipment->fresh()->tracking_review);

        $this->send($this->body('Teleported', createdAt: '2026-12-13T11:00:00.000Z'))->assertOk();
        $shipment->refresh();
        $this->assertSame('Teleported', $shipment->tracking_status);
        $this->assertStringContainsString('no documentado', $shipment->tracking_review);
        $this->assertSame('payment-received', $shipment->order->fresh()->status);
        $this->assertSame(2, EnviaTrackingEvent::query()->where('result', EnviaTrackingEvent::REVIEW)->count());

        // Retoma su curso: la revisión se limpia.
        $this->send($this->body('Out for Delivery', createdAt: '2026-12-13T12:00:00.000Z'))->assertOk();
        $this->assertNull($shipment->fresh()->tracking_review);
    }

    public function test_delivery_of_a_cancelled_order_is_recorded_but_does_not_change_it(): void
    {
        $shipment = $this->shipment(orderStatus: 'cancelled');

        $this->send($this->body('Delivered'))->assertOk();

        $shipment->refresh();
        $this->assertNotNull($shipment->delivered_at);
        $this->assertSame('cancelled', $shipment->order->fresh()->status);
        $this->assertStringContainsString('no se cambió', $shipment->tracking_review);
        $this->assertSame(EnviaTrackingEvent::REVIEW, EnviaTrackingEvent::query()->sole()->result);
    }

    public function test_a_dispatched_order_also_becomes_delivered(): void
    {
        $shipment = $this->shipment(orderStatus: 'dispatched');

        $this->send($this->body('delivered'))->assertOk();

        $this->assertSame('Delivered', $shipment->fresh()->tracking_status);
        $this->assertSame('delivered', $shipment->order->fresh()->status);
    }

    public function test_unknown_tracking_numbers_are_acknowledged_and_kept_apart(): void
    {
        $shipment = $this->shipment();
        $failed = $this->shipment('7000000009', attributes: ['status' => EnviaShipment::FAILED, 'active_order_id' => null]);

        $this->send($this->body('Delivered', '9999999999'))->assertOk();
        $this->send($this->body('Delivered', '7000000009'))->assertOk();

        $this->assertSame(2, EnviaTrackingEvent::query()->where('result', EnviaTrackingEvent::UNMATCHED)->whereNull('envia_shipment_id')->count());
        $this->assertNull($shipment->fresh()->tracking_status);
        $this->assertNull($failed->fresh()->tracking_status);
    }

    public function test_signed_but_unsupported_or_malformed_notices_are_acknowledged_and_ignored(): void
    {
        $this->shipment();

        $this->send($this->body(), ['event' => 'surcharge'])->assertOk()->assertJson(['ignored' => true]);
        $this->send(json_encode(['type' => 'tracking.simple', 'data' => ['status' => 'Delivered']]))->assertOk()->assertJson(['ignored' => true]);
        $this->send('no es json')->assertOk()->assertJson(['ignored' => true]);

        $this->assertSame(0, EnviaTrackingEvent::query()->count());
    }

    // ── Respaldo: envia:rastrear ────────────────────────────────────────

    public function test_polling_applies_statuses_without_copying_customer_data(): void
    {
        $delivered = $this->shipment('7000000001');
        $moving = $this->shipment('7000000002');

        Http::fake(['api-test.envia.com/ship/generaltrack/' => Http::response($this->trackResponse([
            [
                'trackingNumber' => '7000000001', 'status' => 'Delivered', 'deliveredAt' => '2026-12-13 12:00:00',
                'destination' => ['name' => 'Ana López', 'phone' => '3311112222', 'email' => 'ana@example.com'],
                'eventHistory' => [['event' => 'Entregado', 'description' => '', 'location' => 'GDL', 'date' => '2026-12-13 12:00:00']],
            ],
            ['trackingNumber' => '7000000002', 'status' => 'Shipped', 'eventHistory' => []],
        ]))]);

        $this->artisan('envia:rastrear')
            ->expectsOutputToContain('2 consultadas · 2 con cambio · 0 sin cambio · 0 sin respuesta de Envia')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-test.envia.com/ship/generaltrack/'
            && $request['trackingNumbers'] === ['7000000001', '7000000002']
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));

        $this->assertSame('delivered', $delivered->order->fresh()->status);
        $this->assertSame('Shipped', $moving->fresh()->tracking_status);
        $this->assertSame('dispatched', $moving->order->fresh()->status);
        $this->assertNotNull($moving->fresh()->tracked_at);

        $stored = json_encode(EnviaTrackingEvent::query()->pluck('payload'));
        $this->assertStringNotContainsString('Ana López', $stored);
        $this->assertStringNotContainsString('3311112222', $stored);
        $this->assertStringNotContainsString('ana@example.com', $stored);
        $this->assertSame(EnviaTrackingEvent::POLL, EnviaTrackingEvent::query()->first()->source);
    }

    public function test_polling_skips_recent_delivered_and_unchanged_shipments(): void
    {
        $this->shipment('7000000001', attributes: ['tracked_at' => now()->subMinutes(30)]);
        $this->shipment('7000000002', attributes: ['delivered_at' => now()->subDay(), 'tracking_status' => 'Delivered']);
        $same = $this->shipment('7000000003', attributes: ['tracking_status' => 'Shipped', 'tracking_status_at' => now()->subHour()]);

        Http::fake(['api-test.envia.com/ship/generaltrack/' => Http::response($this->trackResponse([
            ['trackingNumber' => '7000000003', 'status' => 'Shipped', 'eventHistory' => []],
        ]))]);

        $this->artisan('envia:rastrear')
            ->expectsOutputToContain('1 consultadas · 0 con cambio · 1 sin cambio')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request['trackingNumbers'] === ['7000000003']);
        $this->assertSame(0, EnviaTrackingEvent::query()->count());
        $this->assertCount(0, $same->fresh()->events ?? []);
    }

    public function test_polling_without_shipments_does_not_call_envia(): void
    {
        $this->artisan('envia:rastrear')->expectsOutputToContain('No hay guías por rastrear.')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_polling_errors_are_reported_and_change_nothing(): void
    {
        $shipment = $this->shipment();

        Http::fake(['api-test.envia.com/ship/generaltrack/' => Http::response(['meta' => 'error', 'error' => ['code' => 1129, 'description' => 'Error', 'message' => 'Demasiadas guías']])]);

        $this->artisan('envia:rastrear')->expectsOutputToContain('Demasiadas guías')->assertFailed();

        $this->assertNull($shipment->fresh()->tracking_status);
        $this->assertNull($shipment->fresh()->tracked_at);
    }

    public function test_a_specific_tracking_number_can_be_checked_on_demand(): void
    {
        $this->shipment('7000000001', attributes: ['tracked_at' => now()->subMinutes(5)]);
        $this->shipment('7000000002');

        Http::fake(['api-test.envia.com/ship/generaltrack/' => Http::response($this->trackResponse([
            ['trackingNumber' => '7000000001', 'status' => 'Picked Up', 'eventHistory' => []],
        ]))]);

        $this->artisan('envia:rastrear', ['--guia' => ['7000000001']])->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request['trackingNumbers'] === ['7000000001']);
        Http::assertSentCount(1);
    }

    public function test_the_panel_shows_the_tracking_timeline(): void
    {
        $shipment = $this->shipment();

        $this->send($this->body('Out for Delivery', createdAt: '2026-12-13T16:00:00.000Z'))->assertOk();
        $this->send($this->body('Shipped', createdAt: '2026-12-13T10:00:00.000Z'))->assertOk();
        $this->send($this->body('Address error', createdAt: '2026-12-13T17:00:00.000Z'))->assertOk();

        $html = view('filament.envia.shipments', [
            'shipments' => EnviaShipment::query()->whereKey($shipment->id)->with(['staff', 'trackingEvents'])->get(),
        ])->render();

        $this->assertStringContainsString('Rastreo', $html);
        $this->assertStringContainsString('En reparto', $html);
        $this->assertStringContainsString('llegó tarde', $html);
        $this->assertStringContainsString('Guadalajara, MX', $html);
        $this->assertStringContainsString('Revisa el envío', $html);
    }

    public function test_the_tracking_backup_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('envia:rastrear')->assertSuccessful();
    }
}
