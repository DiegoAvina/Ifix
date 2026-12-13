<?php

namespace Tests\Feature;

use App\Exceptions\Shipping\EnviaException;
use App\Services\Shipping\Envia\EnviaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Cliente de Envia.com con la API simulada: ninguna prueba sale a internet
 * ni genera guías. Formatos de respuesta tomados de docs.envia.com
 * (shipping-rates, track-shipments, cancel-shipment, carriers-by-country,
 * geocodes-api-overview, errors-shipping-api).
 */
class EnviaClientTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'token-secreto-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Sleep::fake();

        config([
            'envia.token' => self::TOKEN,
            'envia.base_url' => 'https://api-test.envia.com',
            'envia.queries_url' => 'https://queries.test.envia.com',
            'envia.geocodes_url' => 'https://geocodes.envia.com',
            'envia.labels_enabled' => false,
        ]);
    }

    private function client(): EnviaClient
    {
        return app(EnviaClient::class);
    }

    private function expectEnvia(callable $call, string $reason): EnviaException
    {
        try {
            $call();
        } catch (EnviaException $e) {
            $this->assertSame($reason, $e->reason, $e->getMessage());

            return $e;
        }

        $this->fail("Se esperaba EnviaException ({$reason}).");
    }

    public function test_rate_sends_bearer_token_and_returns_the_options(): void
    {
        Http::fake(['api-test.envia.com/ship/rate/' => Http::response([
            'meta' => 'rate',
            'data' => [['carrier' => 'fedex', 'service' => 'ground', 'totalPrice' => 150.5, 'currency' => 'MXN', 'deliveryEstimate' => '2-4 días']],
        ])]);

        $options = $this->client()->rate(['shipment' => ['carrier' => 'fedex']]);

        $this->assertSame('ground', $options[0]['service']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api-test.envia.com/ship/rate/'
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && $request['shipment']['carrier'] === 'fedex');
    }

    public function test_empty_rate_data_means_no_coverage_not_an_error(): void
    {
        Http::fake(['api-test.envia.com/ship/rate/' => Http::response(['meta' => 'rate', 'data' => []])]);

        $this->assertSame([], $this->client()->rate(['shipment' => ['carrier' => 'dhl']]));
    }

    public function test_http_200_with_meta_error_is_a_failure_with_the_envia_code(): void
    {
        Http::fake(['*' => Http::response([
            'meta' => 'error',
            'error' => ['code' => 1125, 'description' => 'Sin cobertura', 'message' => 'El C.P. destino no tiene cobertura'],
        ])]);

        $e = $this->expectEnvia(fn () => $this->client()->rate([]), EnviaException::API);

        $this->assertSame(1125, $e->apiCode);
        $this->assertFalse($e->ambiguous);
        $this->assertStringContainsString('Sin cobertura', $e->getMessage());
        $this->assertStringContainsString('código 1125', $e->getMessage());
    }

    public function test_response_without_meta_is_a_failure(): void
    {
        Http::fake(['*' => Http::response(['code' => 400, 'message' => 'Unmanaged exception: x', 'reference' => 'ep-1'])]);

        $e = $this->expectEnvia(fn () => $this->client()->rate([]), EnviaException::API);

        $this->assertSame(400, $e->apiCode);
    }

    public function test_unexpected_meta_on_a_quote_is_rejected(): void
    {
        Http::fake(['*' => Http::response(['meta' => 'generate', 'data' => []])]);

        $this->expectEnvia(fn () => $this->client()->rate([]), EnviaException::INVALID_RESPONSE);
    }

    public function test_rejected_token_explains_the_environment_mismatch(): void
    {
        Http::fake(['*' => Http::response('Authentication error.', 401, ['Content-Type' => 'text/html'])]);

        $e = $this->expectEnvia(fn () => $this->client()->rate([]), EnviaException::UNAUTHORIZED);

        $this->assertStringContainsString('mismo ambiente', $e->getMessage());
    }

    public function test_missing_token_fails_before_calling_envia(): void
    {
        config(['envia.token' => null]);
        Http::fake();

        $this->expectEnvia(fn () => $this->client()->rate([]), EnviaException::NOT_CONFIGURED);
        Http::assertNothingSent();
    }

    public function test_quotes_retry_transient_server_errors(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('error', 502)
            ->push(['meta' => 'rate', 'data' => [['service' => 'express']]])]);

        $this->assertSame('express', $this->client()->rate([])[0]['service']);
        Http::assertSentCount(2);
    }

    public function test_labels_are_blocked_while_disabled_and_nothing_is_sent(): void
    {
        Http::fake();

        $this->expectEnvia(fn () => $this->client()->generate([]), EnviaException::LABELS_DISABLED);
        $this->expectEnvia(fn () => $this->client()->cancel('fedex', '123'), EnviaException::LABELS_DISABLED);
        Http::assertNothingSent();
    }

    public function test_label_timeout_is_ambiguous_and_never_retried(): void
    {
        config(['envia.labels_enabled' => true]);
        Http::fake(['*' => Http::failedConnection()]);

        $e = $this->expectEnvia(fn () => $this->client()->generate([]), EnviaException::TIMEOUT);

        $this->assertTrue($e->ambiguous);
        $this->assertStringContainsString('verifica en Envia antes de reintentar', $e->getMessage());
        Http::assertSentCount(1);
    }

    public function test_label_html_error_page_is_ambiguous_and_never_retried(): void
    {
        config(['envia.labels_enabled' => true]);
        Http::fake(['*' => Http::response('<html>Bad gateway</html>', 502, ['Content-Type' => 'text/html'])]);

        $e = $this->expectEnvia(fn () => $this->client()->generate([]), EnviaException::SERVER);

        $this->assertTrue($e->ambiguous);
        Http::assertSentCount(1);
    }

    public function test_label_business_error_is_not_ambiguous(): void
    {
        config(['envia.labels_enabled' => true]);
        Http::fake(['*' => Http::response(['meta' => 'error', 'error' => ['code' => 1110, 'description' => 'Saldo insuficiente']])]);

        $e = $this->expectEnvia(fn () => $this->client()->generate([]), EnviaException::API);

        $this->assertFalse($e->ambiguous);
        $this->assertTrue($e->isInsufficientBalance());
    }

    public function test_track_sends_tracking_numbers_and_skips_empty_lists(): void
    {
        Http::fake(['api-test.envia.com/ship/generaltrack/' => Http::response([
            'meta' => 'generaltrack',
            'data' => [['trackingNumber' => '794', 'status' => 'Picked Up', 'eventHistory' => []]],
        ])]);

        $this->assertSame([], $this->client()->track([]));
        Http::assertNothingSent();

        $this->assertSame('Picked Up', $this->client()->track(['794'])[0]['status']);
        Http::assertSent(fn (Request $request) => $request['trackingNumbers'] === ['794']);
    }

    public function test_carriers_use_the_management_api_and_its_http_errors(): void
    {
        Http::fake(['queries.test.envia.com/carrier*' => Http::sequence()
            ->push(['data' => [['name' => 'fedex', 'active' => 1], ['name' => 'estafeta', 'active' => 1]]])
            ->push(['statusCode' => 401, 'error' => 'Unauthorized', 'message' => 'Invalid token'], 401)]);

        $this->assertSame(['fedex', 'estafeta'], array_column($this->client()->carriers(), 'name'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://queries.test.envia.com/carrier?country_code=MX');

        $this->expectEnvia(fn () => $this->client()->carriers(), EnviaException::UNAUTHORIZED);
    }

    public function test_zipcode_lookup_needs_no_token_and_returns_the_state_code(): void
    {
        config(['envia.token' => null]);
        Http::fake(['geocodes.envia.com/zipcode/MX/44720' => Http::response([[
            'zip_code' => '44720',
            'locality' => 'Guadalajara',
            'state' => ['name' => 'Jalisco', 'code' => ['2digit' => 'JA']],
            'suburbs' => ['Oblatos'],
        ]]), 'geocodes.envia.com/zipcode/MX/00000' => Http::response([])]);

        $place = $this->client()->zipcode('44 720')[0];

        $this->assertSame('JA', $place['state']['code']['2digit']);
        $this->assertSame([], $this->client()->zipcode('00000'));
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Authorization'));
    }

    public function test_failure_logs_never_include_the_token_or_the_request_body(): void
    {
        Log::spy();
        Http::fake(['*' => Http::response(['meta' => 'error', 'error' => ['code' => 1127, 'description' => 'Dato faltante']])]);

        $this->expectEnvia(fn () => $this->client()->rate(['destination' => ['phone' => '3312345678']]), EnviaException::API);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $logged = json_encode($context);

            return $message === 'envia.request_failed'
                && $context['api_code'] === 1127
                && ! str_contains($logged, self::TOKEN)
                && ! str_contains($logged, '3312345678');
        })->once();
    }

    public function test_check_command_reports_carriers_and_postcode_without_spending(): void
    {
        Http::fake([
            'queries.test.envia.com/carrier*' => Http::response(['data' => [['name' => 'fedex', 'active' => 1]]]),
            'geocodes.envia.com/*' => Http::response([['locality' => 'Guadalajara', 'state' => ['name' => 'Jalisco', 'code' => ['2digit' => 'JA']], 'suburbs' => []]]),
        ]);

        $this->artisan('envia:verificar --cp=44720')
            ->expectsOutputToContain('PRUEBAS (sandbox)')
            ->expectsOutputToContain('1 paquetería(s): fedex')
            ->expectsOutputToContain('clave de estado: JA')
            ->assertSuccessful();

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/ship/'));
    }
}
