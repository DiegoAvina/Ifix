<?php

namespace Tests\Feature;

use App\Exceptions\Shipping\EnviaException;
use App\Filament\Pages\EnviaSettingsPage;
use App\Mail\Orders\StaffShipmentInstructions;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use App\Models\User;
use App\Services\Shipping\Envia\EnviaClient;
use App\Services\Shipping\Envia\EnviaLabelService;
use App\Services\Shipping\Envia\PackageTrust;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Livewire\Livewire;
use Lunar\Admin\Filament\Resources\OrderResource\Pages\ManageOrder;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Country;
use Lunar\Models\Order;
use Lunar\Models\OrderAddress;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Etapa 4 de Envia: compra de guías (solo sandbox), protección contra
 * duplicados, errores, verificación de intentos ambiguos, etiqueta y
 * botones del panel. Envia está simulado: no se gasta saldo real.
 */
class EnviaLabelTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-de-prueba-secreto';

    private const LABEL_URL = 'https://s3.amazonaws.com/envia-staging/uploads/label.pdf';

    private const PDF = "%PDF-1.4\nguía de prueba";

    private int $orders = 41;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Sleep::fake();
        Storage::fake('local');

        config([
            'envia.token' => self::TOKEN,
            'envia.base_url' => 'https://api-test.envia.com',
            'envia.queries_url' => 'https://queries.test.envia.com',
            'envia.geocodes_url' => 'https://geocodes.envia.com',
        ]);

        $this->seed(DatabaseSeeder::class);

        EnviaSetting::query()->create([
            'carriers' => ['dhl', 'fedex'],
            'labels_enabled' => true,
            'package_content' => 'Productos para detallado automotriz',
            'handling_cost' => 20,
            'sender_name' => 'Almacén IFIX',
            'sender_company' => 'IFIX',
            'sender_email' => 'envios@example.com',
            'sender_phone' => '33 1234 5678',
            'sender_street' => 'Av. Vallarta',
            'sender_number' => '100',
            'sender_district' => 'Americana',
            'sender_city' => 'Guadalajara',
            'sender_state' => 'JA',
            'sender_postcode' => '44100',
        ]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function order(array $attributes = []): Order
    {
        $order = Order::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => 'payment-received',
            'reference' => 'IFIX-'.str_pad((string) ++$this->orders, 4, '0', STR_PAD_LEFT),
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'sub_total' => 30000,
            'shipping_total' => 14900,
            'tax_total' => 0,
            'total' => 44900,
            ...$attributes,
        ]);

        OrderAddress::factory()->create([
            'order_id' => $order->id,
            'type' => 'shipping',
            'first_name' => 'Ana',
            'last_name' => 'López',
            'line_one' => 'Hacienda la venta 2247',
            'line_two' => 'Americana',
            'line_three' => null,
            'delivery_instructions' => null,
            'company_name' => null,
            'city' => 'Mexico',
            'postcode' => '44720',
            'contact_phone' => '3311112222',
            'contact_email' => 'ana@example.com',
            'country_id' => (Country::query()->first() ?? Country::factory()->create())->id,
        ]);

        return $order->fresh();
    }

    private function quote(Order $order, array $attributes = []): EnviaQuote
    {
        return EnviaQuote::query()->create([
            'order_id' => $order->id,
            // Pedido con datos reales (pesos verificados, caja real).
            'purpose' => EnviaQuote::PURPOSE_ORDER,
            'data_trust' => PackageTrust::VERIFIED,
            'box' => ['name' => 'Mediana', 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 15, 'weight_kg' => 0.25],
            'weight_kg' => 1.25,
            'products_weight_kg' => 1,
            'warnings' => [],
            'origin' => ['postcode' => '44100', 'city' => 'Guadalajara', 'state' => 'JA'],
            'destination' => ['postcode' => '44720', 'city' => 'Guadalajara', 'state' => 'JA', 'captured_city' => 'Mexico', 'districts' => ['Americana', 'Centro']],
            'customer_paid' => 149,
            'handling_cost' => 20,
            'options' => [
                ['carrier' => 'dhl', 'carrierDescription' => 'DHL', 'service' => 'express', 'serviceDescription' => 'Express', 'deliveryEstimate' => '1 día', 'deliveryDate' => null, 'totalPrice' => 150.0, 'currency' => 'MXN'],
                ['carrier' => 'fedex', 'carrierDescription' => 'FedEx', 'service' => 'ground', 'serviceDescription' => 'Ground', 'deliveryEstimate' => '3 días', 'deliveryDate' => null, 'totalPrice' => 180.0, 'currency' => 'MXN'],
            ],
            'carrier_errors' => [],
            'cheapest_price' => 150,
            'sandbox' => true,
            ...$attributes,
        ]);
    }

    private function staff(bool $admin = true): Staff
    {
        return Staff::query()->create([
            'first_name' => 'Diego', 'last_name' => 'IFIX', 'email' => 'staff'.uniqid().'@example.com',
            'password' => bcrypt('password'), 'admin' => $admin,
        ]);
    }

    private function recipient(array $overrides = []): array
    {
        return [
            'name' => 'Ana López',
            'phone' => '3311112222',
            'email' => 'ana@example.com',
            'company' => '',
            'street' => 'Hacienda la venta',
            'number' => '2247',
            'district' => 'Americana',
            'reference' => 'Portón negro',
            ...$overrides,
        ];
    }

    private function generated(array $data = []): array
    {
        return ['meta' => 'generate', 'data' => [[
            'carrier' => 'dhl',
            'service' => 'express',
            'trackingNumber' => '7700112233',
            'folio' => 'F-1',
            'shipmentId' => 98765,
            'trackUrl' => 'https://test.envia.com/rastreo?label=7700112233',
            'label' => self::LABEL_URL,
            'totalPrice' => 150.0,
            'currentBalance' => 850.0,
            'currency' => 'MXN',
            ...$data,
        ]]];
    }

    /**
     * @param  mixed  $generate  Respuesta de /ship/generate/ (array, Response o Closure).
     */
    private function fakeEnvia(mixed $generate, array $shipments = []): void
    {
        Http::fake([
            'api-test.envia.com/ship/generate/' => is_array($generate) ? Http::response($generate) : $generate,
            'queries.test.envia.com/shipments*' => Http::response(['data' => $shipments, 'total' => count($shipments)]),
            's3.amazonaws.com/*' => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf']),
        ]);
    }

    private function generate(Order $order, ?EnviaQuote $quote = null, int $option = 0, ?Staff $staff = null, array $recipient = []): EnviaShipment
    {
        return app(EnviaLabelService::class)->generate($order, $quote ?? $this->quote($order), $option, $this->recipient($recipient), $staff ?? $this->staff());
    }

    private function generateRequests(): int
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), '/ship/generate/'))->count();
    }

    private function assertRefused(callable $call, string $message): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("Se esperaba InvalidArgumentException ({$message}).");
    }

    // ── Generación ─────────────────────────────────────────────────────

    public function test_generates_the_chosen_option_and_saves_the_label(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();
        $staff = $this->staff();

        $shipment = $this->generate($order, staff: $staff);

        // Cuerpo oficial de /ship/generate/ con la opción y el paquete cotizados.
        $request = Http::recorded(fn (Request $r) => str_contains($r->url(), '/ship/generate/'))->sole()[0];
        $this->assertSame('Bearer '.self::TOKEN, $request->header('Authorization')[0]);
        $body = $request->data();
        $this->assertSame(['type' => 1, 'carrier' => 'dhl', 'service' => 'express', 'orderReference' => 'IFIX-0042'], $body['shipment']);
        $this->assertSame(['printFormat' => 'PDF', 'printSize' => 'STOCK_4X6', 'currency' => 'MXN'], $body['settings']);
        $this->assertSame(1.25, $body['packages'][0]['weight']);
        $this->assertEquals(['length' => 30, 'width' => 20, 'height' => 15], $body['packages'][0]['dimensions']);
        $this->assertSame([
            'name' => 'Almacén IFIX', 'company' => 'IFIX', 'email' => 'envios@example.com', 'phone' => '33 1234 5678',
            'street' => 'Av. Vallarta', 'number' => '100', 'district' => 'Americana', 'city' => 'Guadalajara',
            'state' => 'JA', 'country' => 'MX', 'postalCode' => '44100',
        ], $body['origin']);
        $this->assertSame([
            'name' => 'Ana López', 'email' => 'ana@example.com', 'phone' => '3311112222', 'street' => 'Hacienda la venta',
            'number' => '2247', 'district' => 'Americana', 'city' => 'Guadalajara', 'state' => 'JA', 'country' => 'MX',
            'postalCode' => '44720', 'reference' => 'Portón negro',
        ], $body['destination']);

        // Guardado y asociado al pedido, con quién lo autorizó.
        $shipment->refresh();
        $this->assertSame(EnviaShipment::GENERATED, $shipment->status);
        $this->assertSame($order->id, $shipment->order_id);
        $this->assertSame($order->id, $shipment->active_order_id);
        $this->assertSame($staff->id, $shipment->staff_id);
        $this->assertSame('7700112233', $shipment->tracking_number);
        $this->assertSame(98765, $shipment->envia_shipment_id);
        $this->assertSame('dhl', $shipment->carrier);
        $this->assertSame('express', $shipment->service);
        $this->assertSame(150.0, $shipment->quoted_price);
        $this->assertSame(150.0, $shipment->total_price);
        $this->assertSame(850.0, $shipment->current_balance);
        $this->assertTrue($shipment->sandbox);
        $this->assertSame(self::PDF, Storage::disk('local')->get($shipment->label_path));
        $this->assertStringContainsString('Compra autorizada: DHL Express por $150.00 MXN.', $shipment->events[0]['message']);
        $this->assertSame('Diego IFIX', $shipment->events[0]['staff']);

        // Historial de Lunar.
        $this->assertTrue(Activity::query()->where('subject_id', $order->id)
            ->where('properties->content', 'like', '%guía 7700112233 generada%')->exists());

        // La etiqueta se descarga sin el token de Envia.
        $download = Http::recorded(fn (Request $r) => str_starts_with($r->url(), self::LABEL_URL))->sole()[0];
        $this->assertSame([], $download->header('Authorization'));
    }

    public function test_label_in_base64_is_also_saved(): void
    {
        $this->fakeEnvia($this->generated(['label' => base64_encode(self::PDF)]));

        $shipment = $this->generate($this->order());

        $this->assertSame(self::PDF, Storage::disk('local')->get($shipment->label_path));
    }

    public function test_records_a_different_charged_price(): void
    {
        $this->fakeEnvia($this->generated(['totalPrice' => 162.5]));

        $shipment = $this->generate($this->order());

        $this->assertSame(162.5, $shipment->total_price);
        $this->assertTrue(collect($shipment->events)->contains(fn ($e) => str_contains($e['message'], 'Envia cobró $162.50; la cotización decía $150.00.')));
    }

    // ── Seguridad: ambiente, cotización y datos ────────────────────────

    public function test_production_labels_follow_the_panel_switch(): void
    {
        config(['envia.base_url' => 'https://api.envia.com']);
        $order = $this->order();

        // Encendido: en producción ya no hay bloqueo propio del ambiente.
        $this->assertNotContains(EnviaClient::LABELS_OFF_MESSAGE, app(EnviaLabelService::class)->blockers($order));

        // Apagado: ni el servicio ni el cliente llaman a Envia.
        EnviaSetting::switchLabels(false, 'Diego IFIX');
        Http::fake();
        $this->assertContains(EnviaClient::LABELS_OFF_MESSAGE, app(EnviaLabelService::class)->blockers($order));
        $this->assertRefused(fn () => $this->generate($order, $this->quote($order, ['sandbox' => false])), 'apagada');

        try {
            app(EnviaClient::class)->generate(['shipment' => ['carrier' => 'dhl']]);
            $this->fail('Se esperaba EnviaException.');
        } catch (EnviaException $e) {
            $this->assertSame(EnviaException::LABELS_DISABLED, $e->reason);
        }

        Http::assertNothingSent();
        $this->assertSame(0, EnviaShipment::query()->count());
    }

    public function test_settings_page_switches_label_buying_and_records_who(): void
    {
        $this->actingAs($this->staff(), 'staff');
        EnviaSetting::switchLabels(false, null);
        // La página lista paqueterías y sucursales de Envia (solo consultas).
        Http::fake(['*' => Http::response(['data' => []])]);

        Livewire::test(EnviaSettingsPage::class)
            ->assertSee('Compra de guías: APAGADA')
            ->callAction('toggle_labels')
            ->assertNotified('Compra de guías encendida');

        $settings = EnviaSetting::current();
        $this->assertTrue($settings->labels_enabled);
        $this->assertSame('Diego IFIX', $settings->labels_toggled_by);
        $this->assertTrue(app(EnviaClient::class)->labelsAllowed());

        Livewire::test(EnviaSettingsPage::class)
            ->assertSee('ENCENDIDA (pruebas)')
            ->assertSee('Encendida por Diego IFIX')
            ->callAction('toggle_labels')
            ->assertNotified('Compra de guías apagada');

        $this->assertFalse(EnviaSetting::current()->labels_enabled);
    }

    public function test_disabled_labels_are_refused(): void
    {
        EnviaSetting::switchLabels(false, null);
        $this->fakeEnvia($this->generated());

        $this->assertRefused(fn () => $this->generate($this->order()), 'apagada');
        Http::assertNothingSent();
    }

    public function test_needs_a_valid_quote_and_option(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();

        // Vencida.
        $old = $this->quote($order);
        $old->forceFill(['created_at' => now()->subHours(25)])->save();
        $this->assertRefused(fn () => $this->generate($order, $old), 'ya no es válida');

        // De otro pedido.
        $other = $this->quote($this->order());
        $this->assertRefused(fn () => $this->generate($order, $other), 'no pertenece a este pedido');

        // Sin precios.
        $empty = $this->quote($order, ['options' => [], 'cheapest_price' => null]);
        $this->assertRefused(fn () => $this->generate($order, $empty), 'ya no es válida');

        // El C.P. del pedido cambió desde la cotización.
        $quote = $this->quote($order);
        $order->shippingAddress->update(['postcode' => '44100']);
        $this->assertRefused(fn () => $this->generate($order->fresh(), $quote), 'ya no es válida');
        $order->shippingAddress->update(['postcode' => '44720']);

        // Opción inexistente.
        $this->assertRefused(fn () => $this->generate($order->fresh(), $quote, option: 7), 'Elige una opción');

        Http::assertNothingSent();
        $this->assertSame(0, EnviaShipment::query()->count());
    }

    public function test_labels_are_reserved_for_verified_data_and_real_boxes(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();
        $service = app(EnviaLabelService::class);

        // 1. Cotización de prueba (aunque se le pegue el pedido): nunca vigente ni comprable.
        $test = $this->quote($order, ['purpose' => EnviaQuote::PURPOSE_TEST]);
        $this->assertFalse($service->validQuotes($order)->contains('id', $test->id));
        $this->assertRefused(fn () => $this->generate($order, $test), 'cotización de prueba');

        // 2. Caja SIMULADA.
        $simulated = $this->quote($order, ['box' => ['name' => 'Chica', 'length_cm' => 22, 'width_cm' => 15, 'height_cm' => 10, 'weight_kg' => 0.15, 'is_test' => true]]);
        $this->assertRefused(fn () => $this->generate($order, $simulated), 'caja SIMULADA');
        $this->assertContains($simulated->labelBlocker(), $service->blockers($order));

        // 3. Datos estimados, incompletos o sin dato (cotizaciones anteriores a este cambio).
        foreach ([PackageTrust::ESTIMATED, PackageTrust::INCOMPLETE, null] as $trust) {
            $quote = $this->quote($order, ['data_trust' => $trust]);
            $this->assertRefused(fn () => $this->generate($order, $quote), 'no están verificados');
            $this->assertContains($quote->labelBlocker(), $service->blockers($order));
        }

        Http::assertNothingSent();
        $this->assertSame(0, EnviaShipment::query()->count());

        // Con datos verificados y caja real sí se permite (sandbox simulado).
        $this->assertSame(EnviaShipment::GENERATED, $this->generate($order, $this->quote($order))->status);
    }

    public function test_needs_complete_sender_and_recipient(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();

        $this->assertRefused(fn () => $this->generate($order, recipient: ['district' => '']), 'colonia');
        $this->assertRefused(fn () => $this->generate($order, recipient: ['phone' => 'llamar']), 'teléfono');

        EnviaSetting::query()->first()->update(['sender_phone' => null]);
        $this->assertRefused(fn () => $this->generate($order), 'Envia: Teléfono.');

        Http::assertNothingSent();
    }

    // ── Duplicados ─────────────────────────────────────────────────────

    public function test_a_second_label_for_the_same_order_is_refused(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();
        $quote = $this->quote($order);

        $this->generate($order, $quote);
        $this->assertRefused(fn () => $this->generate($order, $quote, option: 1), 'ya tiene una guía (7700112233)');

        $this->assertSame(1, $this->generateRequests());
        $this->assertSame(1, EnviaShipment::query()->count());
    }

    public function test_the_order_lock_blocks_a_concurrent_purchase(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();
        $lock = Cache::lock('envia:label:order:'.$order->id, 60);
        $lock->get();

        $this->assertRefused(fn () => $this->generate($order), 'Ya se está generando una guía');

        $lock->release();
        Http::assertNothingSent();
    }

    public function test_the_database_rejects_two_active_labels_for_an_order(): void
    {
        $order = $this->order();
        $row = fn () => EnviaShipment::query()->create([
            'order_id' => $order->id, 'active_order_id' => $order->id, 'status' => EnviaShipment::PENDING,
            'carrier' => 'dhl', 'service' => 'express', 'option' => [], 'quoted_price' => 1, 'box' => [],
            'weight_kg' => 1, 'origin' => [], 'destination' => [],
        ]);

        $row();
        $this->expectException(QueryException::class);
        $row();
    }

    // ── Errores ────────────────────────────────────────────────────────

    public function test_insufficient_balance_fails_and_allows_a_new_attempt(): void
    {
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1110, 'description' => 'Insufficient balance', 'message' => 'No tienes saldo']]);
        $order = $this->order();

        $shipment = $this->generate($order);

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertNull($shipment->active_order_id);
        $this->assertSame(1110, $shipment->error_code);
        $this->assertSame('Saldo insuficiente en Envia. Recarga saldo y vuelve a intentar.', $shipment->error_message);
        $this->assertNull(app(EnviaLabelService::class)->activeShipment($order));
        $this->assertSame(1, $this->generateRequests());
    }

    public function test_http_200_with_meta_error_is_a_failure(): void
    {
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1125, 'description' => 'Coverage', 'message' => 'Sin cobertura']]);

        $shipment = $this->generate($this->order());

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertSame(1125, $shipment->error_code);
        $this->assertStringContainsString('Sin cobertura', $shipment->error_message);
    }

    public function test_rejected_token_is_a_failure(): void
    {
        $this->fakeEnvia(Http::response('Authentication error.', 401, ['Content-Type' => 'text/html']));

        $shipment = $this->generate($this->order());

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertStringContainsString('rechazó el token', $shipment->error_message);
    }

    public function test_timeout_is_ambiguous_never_retried_and_blocks_new_attempts(): void
    {
        $this->fakeEnvia(fn () => Http::failedConnection());
        $order = $this->order();
        $quote = $this->quote($order);

        $shipment = $this->generate($order, $quote);

        $this->assertSame(EnviaShipment::AMBIGUOUS, $shipment->status);
        $this->assertSame($order->id, $shipment->active_order_id);
        $this->assertTrue($shipment->needsVerification());
        $this->assertSame(1, $this->generateRequests());

        $this->assertRefused(fn () => $this->generate($order, $quote), 'sin confirmar');
        $this->assertSame(1, $this->generateRequests());
    }

    public function test_html_error_page_is_ambiguous(): void
    {
        $this->fakeEnvia(Http::response('<html>502 Bad Gateway</html>', 502, ['Content-Type' => 'text/html']));

        $this->assertSame(EnviaShipment::AMBIGUOUS, $this->generate($this->order())->status);
        $this->assertSame(1, $this->generateRequests());
    }

    public function test_response_without_tracking_number_is_ambiguous(): void
    {
        $this->fakeEnvia($this->generated(['trackingNumber' => null]));

        $shipment = $this->generate($this->order());

        $this->assertSame(EnviaShipment::AMBIGUOUS, $shipment->status);
        $this->assertStringContainsString('sin número de guía', $shipment->error_message);
    }

    public function test_logs_never_include_the_token_or_customer_data(): void
    {
        Log::spy();
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1110, 'description' => 'x', 'message' => 'y']]);

        $this->generate($this->order());

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
            $encoded = json_encode($context);

            return $message === 'envia.request_failed'
                && ! str_contains($encoded, self::TOKEN)
                && ! str_contains($encoded, 'Hacienda')
                && ! str_contains($encoded, '3311112222');
        });
    }

    public function test_quote_only_answer_is_remembered_and_not_offered_again(): void
    {
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1172, 'description' => 'SERVICE_QUOTE_ONLY', 'message' => 'Quote only']]);
        $order = $this->order();
        $quote = $this->quote($order);

        $shipment = $this->generate($order, $quote, option: 0);

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertTrue(EnviaSetting::current()->isQuoteOnly('dhl', 'express'));
        $this->assertRefused(fn () => $this->generate($order, $quote, option: 0), 'solo cotiza');
        $this->assertSame(1, $this->generateRequests());
    }

    // ── Servicios que exigen sucursal de origen ────────────────────────

    private function branchQuote(Order $order): EnviaQuote
    {
        return $this->quote($order, ['options' => [
            ['carrier' => 'paquetexpress', 'carrierDescription' => 'Paquetexpress', 'service' => 'ground_od', 'serviceDescription' => 'Ocurre - domicilio', 'dropOff' => 'Sucursal a puerta', 'deliveryEstimate' => null, 'deliveryDate' => null, 'totalPrice' => 24.36, 'currency' => 'MXN'],
            ['carrier' => 'paquetexpress', 'carrierDescription' => 'Paquetexpress', 'service' => 'ground', 'serviceDescription' => 'Terrestre', 'dropOff' => 'Puerta a puerta', 'deliveryEstimate' => null, 'deliveryDate' => null, 'totalPrice' => 191.40, 'currency' => 'MXN'],
        ]]);
    }

    public function test_branch_pickup_service_is_refused_before_calling_envia(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();
        $quote = $this->branchQuote($order);

        $this->assertRefused(fn () => $this->generate($order, $quote, option: 0), 'IFIX no tiene sucursal de origen configurada');

        // Ni con la preferencia del panel apagada: sin sucursal configurada no se compra.
        EnviaSetting::current()->update(['exclude_branch_pickup' => false]);
        $this->assertRefused(fn () => $this->generate($order, $quote, option: 0), 'IFIX no tiene sucursal de origen configurada');

        $this->assertSame(0, $this->generateRequests());
        $this->assertSame(0, EnviaShipment::query()->count());

        // La opción puerta a puerta de la misma paquetería sí se puede comprar.
        $this->assertSame(EnviaShipment::GENERATED, $this->generate($order, $quote, option: 1)->status);
    }

    public function test_missing_origin_branch_answer_is_remembered_for_that_service_only(): void
    {
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1127, 'description' => 'Invalid Option', 'message' => 'Origin branch code is required for branch to home service.']]);
        $order = $this->order();
        // Sin dropOff: la cotización no dice que exige sucursal.
        $quote = $this->quote($order, ['options' => [
            ['carrier' => 'paquetexpress', 'carrierDescription' => 'Paquetexpress', 'service' => 'ground_xx', 'serviceDescription' => 'Especial', 'deliveryEstimate' => null, 'deliveryDate' => null, 'totalPrice' => 30.0, 'currency' => 'MXN'],
        ]]);

        $shipment = $this->generate($order, $quote, option: 0);

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertSame(1127, $shipment->error_code);
        $this->assertStringContainsString('sucursal de origen', $shipment->error_message);

        $settings = EnviaSetting::current();
        $this->assertSame(['paquetexpress:ground_xx'], $settings->branch_required_services);
        $this->assertTrue($settings->requiresOriginBranch('paquetexpress', 'ground_xx'));
        // Solo ese servicio: la paquetería y sus otros servicios siguen disponibles.
        $this->assertFalse($settings->requiresOriginBranch('paquetexpress', 'ground'));
        $this->assertFalse($settings->isQuoteOnly('paquetexpress', 'ground_xx'));
        $this->assertNull($settings->branchPickupBlocker(['carrier' => 'paquetexpress', 'service' => 'ground', 'dropOff' => 'Puerta a puerta']));
        $this->assertSame([], $settings->excluded_services ?? []);

        // El siguiente intento con ese servicio ya no llega a Envia.
        $this->assertRefused(fn () => $this->generate($order, $quote, option: 0), 'sucursal de origen');
        $this->assertSame(1, $this->generateRequests());
    }

    public function test_other_1127_errors_are_not_learned(): void
    {
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1127, 'description' => 'Invalid Option', 'message' => 'The service is not available for this route.']]);
        $order = $this->order();

        $shipment = $this->generate($order, $this->quote($order), option: 0);

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertSame([], EnviaSetting::current()->branch_required_services ?? []);
        $this->assertNull(EnviaSetting::current()->branchPickupBlocker(['carrier' => 'dhl', 'service' => 'express']));
    }

    // ── Sucursal de origen configurada e instrucciones ─────────────────

    private const GDL01 = ['code' => 'GDL01', 'name' => 'GUADALAJARA', 'address' => 'CALZADA GONZÁLEZ GALLO, 535, GUADALAJARA, C.P. 44460', 'postal_code' => '44460', 'city' => 'GUADALAJARA', 'hours' => null];

    private function withBranch(): void
    {
        // Sucursal configurada e interruptor apagado: los "Sucursal a puerta" se pueden comprar.
        EnviaSetting::current()->update(['origin_branches' => ['paquetexpress' => self::GDL01], 'exclude_branch_pickup' => false]);
    }

    private function generatePayload(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), '/ship/generate/'))->first()[0]->data();
    }

    public function test_branch_pickup_sends_the_origin_branch_code_and_keeps_it(): void
    {
        $this->withBranch();
        $this->fakeEnvia($this->generated(['carrier' => 'paquetexpress', 'service' => 'ground_od']));
        $order = $this->order();

        // Con el interruptor encendido también se rechaza a mano (ver EnviaBranchPickupTest); apagado, se compra.
        $shipment = $this->generate($order, $this->branchQuote($order), option: 0);

        $this->assertSame(EnviaShipment::GENERATED, $shipment->status);
        $this->assertSame('GDL01', $this->generatePayload()['origin']['branchCode']);
        $this->assertSame('Hacienda la venta', $this->generatePayload()['destination']['street']);
        $this->assertSame('GDL01', $shipment->origin_branch['code']);
        $this->assertSame('GDL01', $shipment->origin['branchCode']);
        $this->assertStringContainsString('Llevar a sucursal Paquetexpress GDL01 · GUADALAJARA', $shipment->handoffInstructions());
        $this->assertStringContainsString('Horario: confírmalo con la sucursal', $shipment->handoffInstructions());
    }

    public function test_door_to_door_never_sends_a_branch_code(): void
    {
        $this->withBranch();
        $this->fakeEnvia($this->generated(['carrier' => 'paquetexpress', 'service' => 'ground']));
        $order = $this->order();

        $shipment = $this->generate($order, $this->branchQuote($order), option: 1);

        $this->assertArrayNotHasKey('branchCode', $this->generatePayload()['origin']);
        $this->assertNull($shipment->origin_branch);
        $this->assertSame('Recolección a domicilio: coordínala con la paquetería.', $shipment->handoffInstructions());
    }

    public function test_rejected_origin_branch_is_reported_and_not_learned(): void
    {
        $this->withBranch();
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1127, 'description' => 'Invalid Option', 'message' => 'Origin branch code is required for branch to home service.']]);
        $order = $this->order();

        $shipment = $this->generate($order, $this->branchQuote($order), option: 0);

        $this->assertSame(EnviaShipment::FAILED, $shipment->status);
        $this->assertStringContainsString('Envia rechazó la sucursal de origen GDL01', $shipment->error_message);
        $this->assertSame([], EnviaSetting::current()->branch_required_services ?? []);
    }

    public function test_collaborators_get_the_instructions_by_email(): void
    {
        Mail::fake();
        config(['mail.order_notify' => ['bodega@ifix.test']]);
        $this->withBranch();
        $this->fakeEnvia($this->generated(['carrier' => 'paquetexpress', 'service' => 'ground_od']));
        $order = $this->order();
        $staff = $this->staff();

        $shipment = $this->generate($order, $this->branchQuote($order), option: 0, staff: $staff);

        Mail::assertQueued(StaffShipmentInstructions::class, 2);
        Mail::assertQueued(StaffShipmentInstructions::class, fn ($mail) => $mail->hasTo('bodega@ifix.test'));
        Mail::assertQueued(StaffShipmentInstructions::class, fn ($mail) => $mail->hasTo($staff->email));
        $this->assertStringContainsString('Instrucciones enviadas por correo a 2 personas', collect($shipment->fresh()->events)->pluck('message')->implode("\n"));

        $mail = new StaffShipmentInstructions($shipment->fresh());
        $this->assertSame('[PRUEBA] Pedido '.$order->reference.': llevar a sucursal Paquetexpress GDL01', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('Llévalo a la sucursal Paquetexpress GDL01', $html);
        $this->assertStringContainsString('CALZADA GONZÁLEZ GALLO, 535', $html);
        $this->assertStringContainsString('confírmalo con la sucursal antes de ir', $html);
        $this->assertStringContainsString('7700112233', $html);
        $this->assertStringContainsString('PRUEBA (sandbox de Envia)', $html);
        // La etiqueta va adjunta.
        $this->assertCount(1, $mail->attachments());
    }

    public function test_door_to_door_instructions_say_to_wait_for_the_pickup(): void
    {
        Mail::fake();
        $this->fakeEnvia($this->generated());
        $order = $this->order();

        $shipment = $this->generate($order);

        $mail = new StaffShipmentInstructions($shipment->fresh());
        $this->assertStringContainsString('guía lista, espera la recolección', $mail->envelope()->subject);
        $this->assertStringContainsString('Coordina la recolección con DHL', $mail->render());
        Mail::assertQueued(StaffShipmentInstructions::class);
    }

    public function test_no_instructions_email_when_the_label_fails(): void
    {
        Mail::fake();
        $this->fakeEnvia(['meta' => 'error', 'error' => ['code' => 1110, 'description' => 'Saldo', 'message' => 'Insufficient balance']]);
        $order = $this->order();

        $this->generate($order);

        Mail::assertNothingQueued();
    }

    public function test_panel_shows_where_to_take_the_package(): void
    {
        $this->withBranch();
        $order = $this->order();
        $this->branchQuote($order);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('envia_label')
            ->assertSee('Llevar a sucursal GDL01 (GUADALAJARA)')
            ->assertDontSee('No disponible');

        $this->fakeEnvia($this->generated(['carrier' => 'paquetexpress', 'service' => 'ground_od']));
        $this->generate($order, EnviaQuote::query()->latest('id')->first(), option: 0);

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Entrega a la paquetería')
            ->assertSee('Llevar a sucursal Paquetexpress GDL01');
    }

    public function test_panel_shows_branch_pickup_options_disabled_with_the_reason(): void
    {
        $order = $this->order();
        $this->branchQuote($order);
        $this->actingAs($this->staff(), 'staff');

        $this->fakeEnvia($this->generated());

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('envia_label')
            ->assertActionDataSet(['option' => '1'])
            ->assertSee('No disponible: Requiere llevar el paquete a una sucursal');

        // Aunque alguien fuerce la opción deshabilitada, el servidor la rechaza sin llamar a Envia.
        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('envia_label', ['option' => '0', 'confirm' => true])
            ->assertNotified('No se generó la guía');

        Http::assertNothingSent();
        $this->assertSame(0, EnviaShipment::query()->count());
    }

    public function test_documented_quote_only_service_is_not_offered_in_the_panel(): void
    {
        $order = $this->order();
        $this->quote($order, ['options' => [
            ['carrier' => 'estafeta', 'carrierDescription' => 'Estafeta', 'service' => 'ground', 'serviceDescription' => 'Terrestre', 'deliveryEstimate' => null, 'deliveryDate' => null, 'totalPrice' => 150.22, 'currency' => 'MXN'],
            ['carrier' => 'estafeta', 'carrierDescription' => 'Estafeta', 'service' => 'local', 'serviceDescription' => 'Metropolitano', 'deliveryEstimate' => null, 'deliveryDate' => null, 'totalPrice' => 124.72, 'currency' => 'MXN'],
        ]]);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('envia_label')
            ->assertActionDataSet(['option' => '1'])
            ->assertSee('Metropolitano')
            ->assertDontSee('Terrestre');
    }

    // ── Verificación de intentos ambiguos ──────────────────────────────

    public function test_verification_finds_the_label_created_after_a_timeout(): void
    {
        Mail::fake();
        $this->fakeEnvia(fn () => Http::failedConnection(), shipments: [
            ['id' => 555, 'tracking_number' => '7700999', 'folio' => 'F-9', 'service' => 'express', 'status' => 'Created', 'created_at' => now()->toDateTimeString(), 'grand_total' => 150, 'canceled' => 0, 'order_identifier' => 'IFIX-0042', 'consignee_name' => 'Ana López'],
            ['id' => 556, 'tracking_number' => '7700888', 'service' => 'ground', 'status' => 'Canceled', 'canceled' => 1],
        ]);
        $order = $this->order();
        $staff = $this->staff();
        $service = app(EnviaLabelService::class);
        $shipment = $this->generate($order, staff: $staff);

        // No se resuelve sin buscar primero.
        $this->assertRefused(fn () => $service->confirmCreated($shipment, '555', $staff), 'Primero busca en Envia');

        $service->verify($shipment, $staff);

        $search = Http::recorded(fn (Request $r) => str_contains($r->url(), '/shipments'))->sole()[0];
        $this->assertStringContainsString('date_from='.now()->subDay()->toDateString(), $search->url());
        $this->assertStringContainsString('date_to='.now()->addDay()->toDateString(), $search->url());

        $candidates = $shipment->fresh()->verification['candidates'];
        $this->assertCount(1, $candidates); // la cancelada no cuenta
        $this->assertTrue($candidates[0]['matches_reference']);
        $this->assertSame(['consignee_name' => 'Ana López'], $candidates[0]['consignee']);

        $service->confirmCreated($shipment->fresh(), '555', $staff);

        $shipment->refresh();
        $this->assertSame(EnviaShipment::GENERATED, $shipment->status);
        $this->assertSame('7700999', $shipment->tracking_number);
        $this->assertSame(555, $shipment->envia_shipment_id);
        $this->assertSame(1, $this->generateRequests()); // nunca se reintentó
        // Ya confirmada, el personal recibe las instrucciones (sin etiqueta adjunta: se baja de Envia).
        Mail::assertQueued(StaffShipmentInstructions::class);
    }

    public function test_verification_that_it_was_not_created_allows_a_new_attempt(): void
    {
        // Primer intento: sin respuesta; segundo (tras verificar): guía generada.
        $this->fakeEnvia(Http::sequence()->pushFailedConnection()->push($this->generated()));
        $order = $this->order();
        $quote = $this->quote($order);
        $staff = $this->staff();
        $service = app(EnviaLabelService::class);
        $shipment = $this->generate($order, $quote, staff: $staff);

        $this->assertRefused(fn () => $service->confirmNotCreated($shipment, $staff), 'Primero busca en Envia');

        $service->verify($shipment, $staff);
        $service->confirmNotCreated($shipment->fresh(), $staff);

        $this->assertSame(EnviaShipment::FAILED, $shipment->fresh()->status);
        $this->assertNull($shipment->fresh()->active_order_id);
        $this->assertNull($service->activeShipment($order));

        // Ahora sí se puede volver a intentar.
        $this->assertSame(EnviaShipment::GENERATED, $this->generate($order, $quote, staff: $staff)->status);
    }

    public function test_failed_search_does_not_unlock_the_order(): void
    {
        Http::fake([
            'api-test.envia.com/ship/generate/' => fn () => Http::failedConnection(),
            'queries.test.envia.com/shipments*' => Http::response(['message' => 'Unauthorized'], 401),
        ]);
        $order = $this->order();
        $staff = $this->staff();
        $service = app(EnviaLabelService::class);
        $shipment = $this->generate($order, staff: $staff);

        // (la búsqueda responde 401: se registra el error y no desbloquea)
        $service->verify($shipment, $staff);

        $this->assertNotNull($shipment->fresh()->verification['error']);
        $this->assertRefused(fn () => $service->confirmNotCreated($shipment->fresh(), $staff), 'Primero busca en Envia');
        $this->assertSame(EnviaShipment::AMBIGUOUS, $shipment->fresh()->status);
    }

    public function test_an_interrupted_pending_attempt_needs_verification(): void
    {
        $order = $this->order();
        $shipment = EnviaShipment::query()->create([
            'order_id' => $order->id, 'active_order_id' => $order->id, 'status' => EnviaShipment::PENDING,
            'carrier' => 'dhl', 'service' => 'express', 'option' => [], 'quoted_price' => 150, 'box' => [],
            'weight_kg' => 1, 'origin' => [], 'destination' => [], 'requested_at' => now(),
        ]);

        $this->assertFalse($shipment->needsVerification());
        $this->travel(EnviaShipment::STALE_PENDING_MINUTES + 1)->minutes();
        $this->assertTrue($shipment->fresh()->needsVerification());
    }

    // ── Etiqueta ───────────────────────────────────────────────────────

    public function test_staff_downloads_the_label_and_others_cannot(): void
    {
        $this->fakeEnvia($this->generated());
        $shipment = $this->generate($this->order());
        $url = route('admin.envia.label', $shipment);

        $this->get($url)->assertRedirect();

        $this->actingAs($this->staff(admin: false), 'staff')->get($url)->assertForbidden();

        $this->actingAs($this->staff(), 'staff')->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="guia-7700112233.pdf"');

        $this->get($url.'?descargar=1')
            ->assertHeader('Content-Disposition', 'attachment; filename="guia-7700112233.pdf"');
    }

    public function test_label_is_fetched_again_if_the_copy_was_not_saved(): void
    {
        Http::fake([
            'api-test.envia.com/ship/generate/' => Http::response($this->generated()),
            's3.amazonaws.com/*' => Http::sequence()->push('error', 500)->push(self::PDF),
        ]);
        $shipment = $this->generate($this->order());
        $this->assertNull($shipment->label_path);

        $this->assertSame(self::PDF, app(EnviaLabelService::class)->labelPdf($shipment));
        $this->assertNotNull($shipment->fresh()->label_path);
    }

    // ── Panel ──────────────────────────────────────────────────────────

    public function test_staff_generates_a_label_from_the_order_with_confirmation(): void
    {
        $this->fakeEnvia($this->generated());
        $order = $this->order();
        $this->quote($order);
        $staff = $this->staff();
        $this->actingAs($staff, 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('envia_label')
            ->assertActionHidden('envia_label_pdf')
            ->mountAction('envia_label')
            ->assertActionDataSet(['option' => '0', 'street' => 'Hacienda la venta', 'number' => '2247', 'district' => 'Americana', 'phone' => '3311112222'])
            ->assertSee('$150.00 MXN')
            ->assertSee('saldo de pruebas')
            ->callMountedAction()
            ->assertHasActionErrors(['confirm' => 'accepted']);

        Http::assertNothingSent();

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('envia_label', ['option' => '1', 'confirm' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('Guía generada');

        $shipment = EnviaShipment::query()->sole();
        $this->assertSame('fedex', $shipment->carrier);
        $this->assertSame(180.0, $shipment->quoted_price);
        $this->assertSame($staff->id, $shipment->staff_id);

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('envia_label')
            ->assertActionVisible('envia_label_pdf')
            ->assertActionVisible('envia_shipments')
            ->assertSee('Guía de envío')
            ->assertSee('7700112233')
            ->mountAction('envia_shipments')
            ->assertSee('Compra autorizada')
            ->assertSee('Diego IFIX');
    }

    public function test_panel_explains_why_a_label_cannot_be_generated(): void
    {
        EnviaSetting::switchLabels(false, null);
        $order = $this->order();
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->mountAction('envia_label')
            ->assertSee('Todavía no se puede generar la guía')
            ->assertSee('La compra de guías está apagada')
            ->assertSee('Abrir configuración de Envia')
            ->assertSee('No hay una cotización vigente');
    }

    public function test_panel_verifies_an_ambiguous_attempt(): void
    {
        $this->fakeEnvia(fn () => Http::failedConnection());
        $order = $this->order();
        $this->generate($order);
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('envia_label')
            ->assertActionVisible('envia_verify')
            ->assertSee('Por verificar en Envia')
            ->callAction('envia_verify', ['result' => 'none', 'checked_panel' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('Verificación guardada');

        $this->assertNull(app(EnviaLabelService::class)->activeShipment($order));
    }
}
