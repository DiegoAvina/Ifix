<?php

namespace Tests\Feature;

use App\Filament\Resources\EnviaShipmentResource;
use App\Filament\Resources\EnviaShipmentResource\Pages\ListEnviaShipments;
use App\Filament\Resources\EnviaShipmentResource\Widgets\ShipmentSummary;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaShipment;
use App\Models\User;
use App\Services\Shipping\Envia\PackageTrust;
use App\Services\Shipping\Envia\ShipmentReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Currency;
use Lunar\Models\Order;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Etapa 10 de Envia: página "Envíos" del panel con costos y rentabilidad.
 * Solo lectura; nunca consulta a Envia.
 */
class EnviaShipmentReportTest extends TestCase
{
    use RefreshDatabase;

    private int $orders = 0;

    private int $trackings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Currency::factory()->create(['code' => 'MXN', 'default' => true, 'decimal_places' => 2]);
        config(['envia.base_url' => 'https://api.envia.com']);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function staff(bool $admin = true, ?string $permission = null): Staff
    {
        $staff = Staff::query()->create([
            'first_name' => 'Equipo', 'last_name' => 'IFIX', 'email' => 'staff'.uniqid().'@example.com',
            'password' => 'password', 'admin' => $admin,
        ]);

        if ($permission) {
            $staff->givePermissionTo(Permission::findOrCreate($permission, 'staff'));
        }

        return $staff;
    }

    /**
     * Guía con su pedido (envío cobrado en pesos) y su cotización (manejo).
     */
    private function shipment(float $charged, ?float $enviaPrice, float $handling = 0, array $attributes = []): EnviaShipment
    {
        $order = Order::factory()->create([
            'user_id' => User::factory()->create(['email' => 'privado'.$this->orders.'@example.com'])->id,
            'status' => 'dispatched',
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'reference' => 'IFIX-R'.str_pad((string) ++$this->orders, 3, '0', STR_PAD_LEFT),
            'shipping_total' => (int) round($charged * 100),
        ]);

        $quote = EnviaQuote::query()->create([
            'order_id' => $order->id, 'purpose' => EnviaQuote::PURPOSE_ORDER, 'data_trust' => PackageTrust::VERIFIED,
            'box' => ['name' => 'Mediana'], 'weight_kg' => 1, 'products_weight_kg' => 0.8, 'warnings' => [],
            'origin' => [], 'destination' => [], 'customer_paid' => $charged, 'handling_cost' => $handling,
            'options' => [], 'carrier_errors' => [], 'cheapest_price' => $enviaPrice, 'sandbox' => false,
        ]);

        return EnviaShipment::query()->create([
            'order_id' => $order->id,
            'active_order_id' => $order->id,
            'envia_quote_id' => $quote->id,
            'status' => EnviaShipment::GENERATED,
            'carrier' => 'paquetexpress',
            'service' => 'ground_od',
            'option' => ['carrierDescription' => 'Paquetexpress', 'serviceDescription' => 'Ocurre - domicilio'],
            'quoted_price' => $enviaPrice,
            'total_price' => $enviaPrice,
            'box' => ['name' => 'Mediana'],
            'weight_kg' => 1,
            'origin' => [],
            'destination' => ['name' => 'Ana Cliente Privada', 'phone' => '3311112222', 'email' => 'ana@example.com', 'street' => 'Calle Secreta 123'],
            'tracking_number' => '70000000'.str_pad((string) ++$this->trackings, 2, '0', STR_PAD_LEFT),
            'sandbox' => false,
            ...$attributes,
        ]);
    }

    // ── Cálculo ─────────────────────────────────────────────────────────

    public function test_margin_is_charged_minus_envia_and_handling(): void
    {
        $report = app(ShipmentReport::class);

        $profit = $report->row($this->shipment(79, 24.36, 10));
        $this->assertSame(79.0, $profit['charged']);
        $this->assertSame(24.36, $profit['envia']);
        $this->assertSame(10.0, $profit['handling']);
        $this->assertSame(34.36, $profit['real_cost']);
        $this->assertSame(44.64, $profit['margin']);

        $loss = $report->row($this->shipment(79, 124.72));
        $this->assertSame(-45.72, $loss['margin']);
    }

    public function test_free_shipping_counts_as_zero_charged(): void
    {
        $row = app(ShipmentReport::class)->row($this->shipment(0, 124.72));

        $this->assertSame(0.0, $row['charged']);
        $this->assertSame(-124.72, $row['margin']);
    }

    public function test_quoted_price_is_used_and_flagged_when_envia_did_not_report_a_price(): void
    {
        $row = app(ShipmentReport::class)->row($this->shipment(79, 50, attributes: ['total_price' => null]));

        $this->assertSame(50.0, $row['envia']);
        $this->assertTrue($row['envia_estimated']);
        $this->assertSame(29.0, $row['margin']);
    }

    public function test_attempts_that_were_not_generated_have_no_cost(): void
    {
        $row = app(ShipmentReport::class)->row($this->shipment(79, 50, attributes: ['status' => EnviaShipment::FAILED, 'active_order_id' => null]));

        $this->assertNull($row['margin']);
        $this->assertNull($row['envia']);
    }

    public function test_summary_totals_and_carrier_breakdown(): void
    {
        $this->shipment(79, 24.36, 10);
        $this->shipment(79, 124.72);
        $this->shipment(169, 124.72, attributes: ['carrier' => 'estafeta', 'option' => ['carrierDescription' => 'Estafeta']]);
        $this->shipment(79, 300, attributes: ['status' => EnviaShipment::FAILED, 'active_order_id' => null]);
        $this->shipment(79, 24.36, attributes: ['tracking_review' => 'Revisar']);

        $summary = app(ShipmentReport::class)->summary(EnviaShipment::query());

        $this->assertSame(4, $summary['count']);
        $this->assertSame(298.16, $summary['envia']);
        $this->assertSame(406.0, $summary['charged']);
        $this->assertSame(10.0, $summary['handling']);
        $this->assertSame(97.84, $summary['margin']);
        $this->assertSame(24.46, $summary['average']);
        $this->assertSame(1, $summary['losses']);
        $this->assertSame(1, $summary['review']);
        $this->assertSame(['Paquetexpress', 'Estafeta'], array_column($summary['carriers'], 'carrier'));
        $this->assertSame(3, $summary['carriers'][0]['count']);
    }

    // ── Página ──────────────────────────────────────────────────────────

    public function test_the_page_lists_shipments_with_costs_and_margin(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $win = $this->shipment(79, 24.36);
        $loss = $this->shipment(79, 124.72);

        Livewire::test(ListEnviaShipments::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$win, $loss])
            ->assertSee('IFIX-R001')
            ->assertSee('Paquetexpress')
            ->assertSee('$54.64')
            ->assertSee('−$45.72');

        Http::assertNothingSent();
    }

    public function test_by_default_only_generated_labels_of_the_active_environment_are_listed(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $real = $this->shipment(79, 24.36);
        $sandbox = $this->shipment(79, 24.36, attributes: ['sandbox' => true]);
        $failed = $this->shipment(79, 24.36, attributes: ['status' => EnviaShipment::FAILED, 'active_order_id' => null]);

        Livewire::test(ListEnviaShipments::class)
            ->assertCanSeeTableRecords([$real])
            ->assertCanNotSeeTableRecords([$sandbox, $failed])
            ->filterTable('environment', 'sandbox')
            ->assertCanSeeTableRecords([$sandbox])
            ->assertCanNotSeeTableRecords([$real])
            ->filterTable('environment', 'real')
            ->filterTable('state', 'failed')
            ->assertCanSeeTableRecords([$failed]);

        // En sandbox el ambiente por omisión es el de pruebas.
        config(['envia.base_url' => 'https://api-test.envia.com']);
        Livewire::test(ListEnviaShipments::class)
            ->assertCanSeeTableRecords([$sandbox])
            ->assertCanNotSeeTableRecords([$real]);
    }

    public function test_tracking_and_carrier_filters(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $pending = $this->shipment(79, 20);
        $created = $this->shipment(79, 20, attributes: ['tracking_status' => 'Created']);
        $transit = $this->shipment(79, 20, attributes: ['tracking_status' => 'Shipped']);
        $delivered = $this->shipment(79, 20, attributes: ['tracking_status' => 'Delivered', 'delivered_at' => now()]);
        $review = $this->shipment(79, 20, attributes: ['tracking_status' => 'Damaged', 'tracking_review' => 'x']);
        $unknown = $this->shipment(79, 20, attributes: ['tracking_status' => 'Algo raro', 'tracking_review' => 'x']);
        $estafeta = $this->shipment(79, 20, attributes: ['carrier' => 'estafeta']);

        Livewire::test(ListEnviaShipments::class)
            ->filterTable('tracking', 'pending')
            ->assertCanSeeTableRecords([$pending, $created, $estafeta])
            ->assertCanNotSeeTableRecords([$transit, $delivered, $review, $unknown])
            ->filterTable('tracking', 'transit')
            ->assertCanSeeTableRecords([$transit])
            ->assertCanNotSeeTableRecords([$pending, $delivered, $review])
            ->filterTable('tracking', 'delivered')
            ->assertCanSeeTableRecords([$delivered])
            ->assertCanNotSeeTableRecords([$transit])
            ->filterTable('tracking', 'review')
            ->assertCanSeeTableRecords([$review, $unknown])
            ->assertCanNotSeeTableRecords([$pending, $transit])
            ->filterTable('tracking', null)
            ->filterTable('carrier', 'estafeta')
            ->assertCanSeeTableRecords([$estafeta])
            ->assertCanNotSeeTableRecords([$pending]);
    }

    public function test_the_summary_follows_the_table_filters(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $this->shipment(79, 24.36);
        $this->shipment(79, 124.72, attributes: ['carrier' => 'estafeta', 'option' => ['carrierDescription' => 'Estafeta']]);
        $this->shipment(79, 999, attributes: ['sandbox' => true]);
        $this->shipment(79, 1, attributes: ['status' => EnviaShipment::AMBIGUOUS, 'active_order_id' => null]);

        Livewire::test(ShipmentSummary::class, ['tableFilters' => ['environment' => ['value' => 'real'], 'state' => ['value' => 'generated']]])
            ->assertSee('Guías compradas')
            ->assertSee('$149.08')
            ->assertSee('−$45.72')
            ->assertDontSee('999')
            ->assertSee('0 / 1');

        Livewire::test(ShipmentSummary::class, ['tableFilters' => ['environment' => ['value' => 'real'], 'carrier' => ['value' => 'estafeta']]])
            ->assertSee('$124.72')
            ->assertDontSee('$24.36');
    }

    public function test_csv_has_costs_but_no_customer_personal_data(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $this->shipment(79, 24.36, 10, ['origin_branch' => ['code' => 'GDL01']]);

        $response = Livewire::test(ListEnviaShipments::class)->call('downloadCsv');
        $download = $response->effects['download'] ?? null;
        $this->assertNotNull($download);
        $csv = base64_decode($download['content']);

        $this->assertStringContainsString('Pedido', $csv);
        $this->assertStringContainsString('IFIX-R001', $csv);
        $this->assertStringContainsString('Sucursal GDL01', $csv);
        $this->assertStringContainsString('44.64', $csv);
        foreach (['Ana Cliente', '3311112222', 'ana@example.com', 'Calle Secreta', 'privado0@example.com'] as $private) {
            $this->assertStringNotContainsString($private, $csv);
        }
        Http::assertNothingSent();
    }

    public function test_only_staff_who_handle_orders_or_settings_can_open_it(): void
    {
        $this->actingAs($this->staff(admin: false), 'staff');
        $this->assertFalse(EnviaShipmentResource::canAccess());

        $this->actingAs($this->staff(admin: false, permission: 'sales:manage-orders'), 'staff');
        $this->assertTrue(EnviaShipmentResource::canAccess());

        $this->actingAs($this->staff(admin: false, permission: 'settings'), 'staff');
        $this->assertTrue(EnviaShipmentResource::canAccess());
    }

    public function test_the_summary_widget_is_registered_for_livewire_requests(): void
    {
        // Sin registrarse, la carga diferida del resumen respondía 419 ("This page has expired").
        $this->actingAs($this->staff(), 'staff');
        $html = $this->get('/lunar/envios')->assertOk()->getContent();
        preg_match('/wire:snapshot="([^"]*shipment-summary[^"]*)"/', $html, $snapshot);
        $this->assertNotEmpty($snapshot);
        preg_match('/__lazyLoad\(&#039;(.+?)&#039;\)/', $html, $lazy);

        $this->withHeaders(['X-Livewire' => '1'])->postJson('/livewire/update', [
            '_token' => csrf_token(),
            'components' => [['snapshot' => html_entity_decode($snapshot[1]), 'updates' => [], 'calls' => [['path' => '', 'method' => '__lazyLoad', 'params' => [html_entity_decode($lazy[1] ?? '')]]]]],
        ])->assertOk()->assertSee('Pagado a Envia');
    }

    public function test_the_page_is_read_only(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $shipment = $this->shipment(79, 24.36);

        $this->assertFalse(EnviaShipmentResource::canCreate());
        $this->assertFalse(EnviaShipmentResource::canEdit($shipment));
        $this->assertFalse(EnviaShipmentResource::canDelete($shipment));
        $this->assertSame(['index'], array_keys(EnviaShipmentResource::getPages()));
    }
}
