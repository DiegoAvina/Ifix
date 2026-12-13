<?php

namespace Tests\Feature;

use App\Mail\Orders\OrderDelivered;
use App\Mail\Orders\OrderDispatched;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\EnviaTrackingEvent;
use App\Models\User;
use App\Services\Shipping\Envia\EnviaTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Lunar\Models\Currency;
use Lunar\Models\Order;
use RuntimeException;
use Tests\TestCase;

/**
 * Etapa 8 de Envia: avisos al cliente por correo cuando el rastreo cambia
 * el pedido a "Enviado" o "Entregado". Envia está simulado.
 */
class EnviaCustomerNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'cliente@example.com';

    private int $orders = 0;

    private int $events = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Currency::factory()->create(['code' => 'MXN', 'default' => true, 'decimal_places' => 2]);
        EnviaSetting::query()->create(['carriers' => ['paquetexpress'], 'notify_customers' => true]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function shipment(string $orderStatus = 'payment-received', array $attributes = [], ?string $email = self::EMAIL): EnviaShipment
    {
        $order = Order::factory()->create([
            'user_id' => $email ? User::factory()->create(['email' => $email])->id : null,
            'status' => $orderStatus,
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'reference' => 'IFIX-N'.str_pad((string) ++$this->orders, 3, '0', STR_PAD_LEFT),
        ]);

        return EnviaShipment::query()->create([
            'order_id' => $order->id,
            'active_order_id' => $order->id,
            'status' => EnviaShipment::GENERATED,
            'carrier' => 'paquetexpress',
            'service' => 'ground_od',
            'option' => ['carrierDescription' => 'Paquetexpress', 'serviceDescription' => 'Ocurre - domicilio'],
            'quoted_price' => 120,
            'box' => ['name' => 'Chica'],
            'weight_kg' => 1,
            'origin' => [],
            'destination' => [],
            'tracking_number' => '7000000001',
            'track_url' => 'https://envia.com/rastreo?label=7000000001',
            'sandbox' => false,
            ...$attributes,
        ]);
    }

    private function track(string $status, int $hour, string $source = EnviaTrackingEvent::WEBHOOK): ?EnviaTrackingEvent
    {
        return app(EnviaTrackingService::class)->record([
            'key' => ($source === EnviaTrackingEvent::WEBHOOK ? 'wh:' : 'track:').++$this->events,
            'source' => $source,
            'tracking_number' => '7000000001',
            'status' => $status,
            'occurred_at' => Carbon::parse("2026-12-13 {$hour}:00:00", 'UTC'),
        ]);
    }

    private function eventLog(EnviaShipment $shipment): string
    {
        return collect($shipment->fresh()->events)->pluck('message')->implode("\n");
    }

    // ── Avisos ──────────────────────────────────────────────────────────

    public function test_pickup_sends_one_dispatched_email_with_the_tracking_details(): void
    {
        Mail::fake();
        $shipment = $this->shipment();

        $this->track('Created', 8);
        Mail::assertNothingOutgoing();

        $this->track('Picked Up', 10);
        $this->track('Shipped', 12);
        $this->track('Out for Delivery', 14, EnviaTrackingEvent::POLL);

        Mail::assertQueued(OrderDispatched::class, 1);
        Mail::assertQueued(OrderDispatched::class, fn (OrderDispatched $mail) => $mail->hasTo(self::EMAIL)
            && $mail->order->id === $shipment->order_id);
        Mail::assertNotQueued(OrderDelivered::class);

        $shipment->refresh();
        $this->assertSame('dispatched', $shipment->order->status);
        $this->assertNotNull($shipment->customer_dispatched_notified_at);
        $this->assertNull($shipment->customer_delivered_notified_at);
        $this->assertStringContainsString('Aviso al cliente por correo: "Enviado".', $this->eventLog($shipment));
    }

    public function test_delivery_sends_one_delivered_email_even_if_it_arrives_twice(): void
    {
        Mail::fake();
        $shipment = $this->shipment();

        $this->track('Picked Up', 10);
        $this->track('Delivered', 18);
        // El mismo estado por la consulta de respaldo y un reintento del webhook.
        $this->track('Delivered', 18, EnviaTrackingEvent::POLL);
        $this->track('Delivered', 19);

        Mail::assertQueued(OrderDispatched::class, 1);
        Mail::assertQueued(OrderDelivered::class, 1);
        Mail::assertQueued(OrderDelivered::class, fn (OrderDelivered $mail) => $mail->hasTo(self::EMAIL));
        $this->assertSame('delivered', $shipment->order->fresh()->status);
        $this->assertNotNull($shipment->fresh()->customer_delivered_notified_at);
    }

    public function test_a_paid_order_delivered_directly_only_gets_the_delivered_email(): void
    {
        Mail::fake();
        $shipment = $this->shipment();

        $this->track('Delivered', 18);

        Mail::assertNotQueued(OrderDispatched::class);
        Mail::assertQueued(OrderDelivered::class, 1);
        $this->assertNull($shipment->fresh()->customer_dispatched_notified_at);
    }

    public function test_an_order_already_dispatched_from_the_panel_is_not_notified_again(): void
    {
        Mail::fake();
        $shipment = $this->shipment('dispatched');

        $this->track('Picked Up', 10);
        Mail::assertNothingOutgoing();

        // La entrega sí la cambia el rastreo: ese aviso sí sale.
        $this->track('Delivered', 18);
        Mail::assertQueued(OrderDelivered::class, 1);
        Mail::assertNotQueued(OrderDispatched::class);
        $this->assertNull($shipment->fresh()->customer_dispatched_notified_at);
    }

    public function test_a_notice_already_sent_is_never_repeated(): void
    {
        Mail::fake();
        $shipment = $this->shipment(attributes: ['customer_dispatched_notified_at' => now()->subDay()]);

        $this->track('Picked Up', 10);

        $this->assertSame('dispatched', $shipment->order->fresh()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_sandbox_shipments_never_email_the_customer(): void
    {
        Mail::fake();
        $shipment = $this->shipment(attributes: ['sandbox' => true]);

        $this->track('Picked Up', 10);
        $this->track('Delivered', 18);

        Mail::assertNothingOutgoing();
        $this->assertSame('delivered', $shipment->order->fresh()->status);
        $this->assertNull($shipment->fresh()->customer_dispatched_notified_at);
        $this->assertNull($shipment->fresh()->customer_delivered_notified_at);
        $this->assertStringContainsString('Aviso al cliente "Enviado" no enviado: guía de pruebas (sandbox).', $this->eventLog($shipment));
        $this->assertStringContainsString('Aviso al cliente "Entregado" no enviado: guía de pruebas (sandbox).', $this->eventLog($shipment));
    }

    public function test_nothing_is_sent_while_the_switch_is_off(): void
    {
        Mail::fake();
        EnviaSetting::current()->update(['notify_customers' => false]);
        $shipment = $this->shipment();

        $this->track('Picked Up', 10);

        Mail::assertNothingOutgoing();
        $this->assertSame('dispatched', $shipment->order->fresh()->status);
        $this->assertStringContainsString('"Avisar al cliente por correo" está apagado', $this->eventLog($shipment));
    }

    public function test_the_switch_is_off_by_default(): void
    {
        EnviaSetting::query()->delete();

        $this->assertFalse(EnviaSetting::current()->notify_customers);
        $this->assertFalse((bool) EnviaSetting::query()->create(['carriers' => []])->fresh()->notify_customers);
    }

    public function test_incidents_are_not_emailed_to_the_customer(): void
    {
        Mail::fake();
        $shipment = $this->shipment('dispatched');

        foreach (['Address error' => 12, 'Damaged' => 13, 'Returned' => 14, 'Lost' => 15] as $status => $hour) {
            $this->track($status, $hour);
        }

        Mail::assertNothingOutgoing();
        $this->assertNotNull($shipment->fresh()->tracking_review);
    }

    public function test_an_order_without_email_is_logged_and_still_updated(): void
    {
        Mail::fake();
        $shipment = $this->shipment(email: null);

        $this->track('Picked Up', 10);

        Mail::assertNothingOutgoing();
        $this->assertSame('dispatched', $shipment->order->fresh()->status);
        $this->assertNull($shipment->fresh()->customer_dispatched_notified_at);
        $this->assertStringContainsString('el pedido no tiene correo', $this->eventLog($shipment));
    }

    public function test_a_mail_failure_does_not_break_tracking_and_logs_no_email_address(): void
    {
        $logs = [];
        Log::listen(function (MessageLogged $log) use (&$logs) {
            $logs[] = $log->message.json_encode($log->context);
        });
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp caído para '.self::EMAIL));
        $shipment = $this->shipment();

        $this->track('Picked Up', 10);

        $shipment->refresh();
        $this->assertSame('dispatched', $shipment->order->status);
        $this->assertSame('Picked Up', $shipment->tracking_status);
        $this->assertNull($shipment->customer_dispatched_notified_at);
        $this->assertStringContainsString('No se pudo mandar el aviso al cliente "Enviado"', $this->eventLog($shipment));
        $this->assertStringContainsString('envia.customer_notice.failed', implode("\n", $logs));
        $this->assertStringNotContainsString(self::EMAIL, implode("\n", $logs));
    }

    // ── Contenido ───────────────────────────────────────────────────────

    public function test_the_dispatched_email_shows_carrier_tracking_number_and_https_link(): void
    {
        $shipment = $this->shipment();

        $html = (new OrderDispatched($shipment->order))->render();

        $this->assertStringContainsString('va en camino', (new OrderDispatched($shipment->order))->envelope()->subject);
        $this->assertStringContainsString('Paquetexpress', $html);
        $this->assertStringContainsString('7000000001', $html);
        $this->assertStringContainsString('Rastrear mi paquete', $html);
        $this->assertStringContainsString('https://envia.com/rastreo?label=7000000001', $html);
    }

    public function test_the_dispatched_email_skips_links_that_are_not_https(): void
    {
        $shipment = $this->shipment(attributes: ['track_url' => 'http://envia.com/rastreo']);

        $html = (new OrderDispatched($shipment->order))->render();

        $this->assertStringContainsString('7000000001', $html);
        $this->assertStringNotContainsString('Rastrear mi paquete', $html);
        $this->assertStringNotContainsString('http://envia.com/rastreo', $html);
        $this->assertStringContainsString('con tu número de guía', $html);
    }

    public function test_the_dispatched_email_still_works_without_a_label(): void
    {
        $shipment = $this->shipment(attributes: ['status' => EnviaShipment::FAILED, 'active_order_id' => null]);

        $html = (new OrderDispatched($shipment->order))->render();

        $this->assertStringContainsString('Tu pedido va en camino', $html);
        $this->assertStringNotContainsString('Número de guía', $html);
    }

    public function test_the_delivered_email_and_its_panel_mailer(): void
    {
        $shipment = $this->shipment();
        $mail = new OrderDelivered($shipment->order);

        $this->assertSame('Tu pedido IFIX-N001 fue entregado', $mail->envelope()->subject);
        $this->assertStringContainsString('ya se entregó', $mail->render());
        $this->assertContains(OrderDelivered::class, config('lunar.orders.statuses.delivered.mailers'));
    }

    // ── Panel ───────────────────────────────────────────────────────────

    public function test_the_panel_shows_when_the_customer_was_notified(): void
    {
        Mail::fake();
        $shipment = $this->shipment();
        $this->track('Picked Up', 10);

        $html = view('filament.envia.shipments', [
            'shipments' => EnviaShipment::query()->whereKey($shipment->id)->with(['staff', 'trackingEvents'])->get(),
        ])->render();

        $this->assertStringContainsString('Avisos al cliente', $html);
        $this->assertStringContainsString('Entregado: no', $html);
        $this->assertStringNotContainsString('Enviado: no', $html);
    }
}
