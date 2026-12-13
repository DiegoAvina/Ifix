<?php

namespace App\Services\Shipping\Envia;

use App\Exceptions\Shipping\EnviaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Única clase que habla con Envia.com (config/envia.php). Los servicios
 * de cotización, guías y rastreo la usan; nada más llama a la API.
 *
 * Reglas de la API (docs.envia.com/docs/errors-shipping-api):
 *  - Envíos responde HTTP 200 aunque falle: el resultado real está en
 *    "meta". meta = "error" trae {code, description, message}; una
 *    respuesta sin "meta" también es un fallo.
 *  - Solo el 401 llega como error HTTP en Envíos. Administración sí usa
 *    códigos HTTP y {statusCode, error, message}. Códigos postales
 *    responde un arreglo sin envoltura ([] = sin datos).
 *  - Generar o cancelar guía nunca se reintenta: si se agota el tiempo,
 *    la operación pudo hacerse y cobrarse (EnviaException::$ambiguous).
 *
 * Los registros de error nunca incluyen el token ni el cuerpo de la
 * petición (lleva nombres, teléfonos y direcciones de clientes).
 */
class EnviaClient
{
    /**
     * Cotiza UNA paquetería (shipment.carrier). POST /ship/rate/
     *
     * @return array<int, array<string, mixed>> Opciones de servicio; vacío = sin cobertura.
     */
    public function rate(array $payload): array
    {
        return $this->shipping('rate', '/ship/rate/', $payload, mutating: false, metas: ['rate', 'rateLtl', 'rateFtl']);
    }

    /**
     * Cotiza varias paqueterías AL MISMO TIEMPO (una petición por
     * paquetería, como exige Envia). El fallo de una no detiene a las demás.
     *
     * @param  array<string, array>  $payloads  Paquetería => cuerpo de /ship/rate/
     * @return array<string, array<int, array<string, mixed>>|EnviaException> Paquetería => opciones o error
     */
    public function rateMany(array $payloads): array
    {
        if ($payloads === []) {
            return [];
        }

        // Falla antes de enviar nada si no hay token.
        $this->authorized();
        $token = (string) config('envia.token');
        $url = config('envia.base_url').'/ship/rate/';
        $started = microtime(true);

        $responses = Http::pool(fn (Pool $pool) => collect($payloads)
            ->map(fn (array $payload, string $carrier) => $pool->as($carrier)
                ->acceptJson()
                ->asJson()
                ->withToken($token)
                ->connectTimeout(config('envia.connect_timeout'))
                ->timeout(config('envia.timeout'))
                ->post($url, $payload))
            ->values()
            ->all());

        $results = [];

        foreach (array_keys($payloads) as $carrier) {
            try {
                $results[$carrier] = $this->interpret('rate', $responses[$carrier] ?? null, mutating: false, metas: ['rate', 'rateLtl', 'rateFtl'], started: $started);
            } catch (EnviaException $e) {
                $results[$carrier] = $e;
            }
        }

        return $results;
    }

    /**
     * Genera la guía y la COBRA del saldo. POST /ship/generate/
     * Bloqueado mientras ENVIA_LABELS_ENABLED sea false.
     *
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $payload): array
    {
        $this->ensureLabelsEnabled();

        return $this->shipping('generate', '/ship/generate/', $payload, mutating: true);
    }

    /**
     * Estado e historial de una o varias guías. POST /ship/generaltrack/
     *
     * @param  string[]  $trackingNumbers
     * @return array<int, array<string, mixed>>
     */
    public function track(array $trackingNumbers): array
    {
        $trackingNumbers = array_values(array_filter(array_map('strval', $trackingNumbers)));

        if ($trackingNumbers === []) {
            return [];
        }

        return $this->shipping('track', '/ship/generaltrack/', ['trackingNumbers' => $trackingNumbers], mutating: false);
    }

    /**
     * Cancela una guía (solo si la paquetería no la ha recogido). POST /ship/cancel/
     * Bloqueado mientras ENVIA_LABELS_ENABLED sea false.
     *
     * @return array<int, array<string, mixed>>
     */
    public function cancel(string $carrier, string $trackingNumber, ?string $folio = null): array
    {
        $this->ensureLabelsEnabled();

        return $this->shipping('cancel', '/ship/cancel/', array_filter([
            'carrier' => $carrier,
            'trackingNumber' => $trackingNumber,
            'folio' => $folio,
        ], fn ($value) => $value !== null && $value !== ''), mutating: true);
    }

    /**
     * Paqueterías de un país (identificador en "name", p. ej. "fedex").
     * GET {queries}/carrier?country_code=MX
     *
     * @return array<int, array<string, mixed>>
     */
    public function carriers(?string $country = null): array
    {
        $started = microtime(true);
        $country ??= config('envia.country');

        try {
            $response = $this->authorized()
                ->retry(2, 300, fn ($e) => $this->isTransient($e), throw: false)
                ->get(config('envia.queries_url').'/carrier', ['country_code' => $country]);
        } catch (ConnectionException) {
            throw $this->fail('carriers', EnviaException::TIMEOUT, 'Envia no respondió a tiempo. Intenta de nuevo.', $started);
        }

        $body = $response->json();

        if ($response->status() === 401) {
            throw $this->unauthorized('carriers', $started);
        }

        if ($response->status() === 429) {
            throw $this->fail('carriers', EnviaException::RATE_LIMITED, 'Demasiadas consultas a Envia. Espera un momento.', $started, httpStatus: 429);
        }

        if ($response->failed() || ! is_array($body) || ! is_array($body['data'] ?? null)) {
            throw $this->fail(
                'carriers',
                $response->serverError() ? EnviaException::SERVER : EnviaException::INVALID_RESPONSE,
                'Envia no devolvió la lista de paqueterías'.(is_array($body) && isset($body['message']) ? ': '.$body['message'] : '.'),
                $started,
                httpStatus: $response->status(),
            );
        }

        return $body['data'];
    }

    /**
     * Envíos creados en la cuenta (solo lectura). Sirve para verificar si
     * una guía se creó después de un tiempo agotado, como indica Envia:
     * "list the shipments created since your request … Retry only when it
     * is not there" (docs.envia.com/docs/errors-shipping-api).
     * GET {queries}/shipments?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD&limit=N
     *
     * @return array<int, array<string, mixed>>
     */
    public function shipments(array $query): array
    {
        $started = microtime(true);

        try {
            $response = $this->authorized()
                ->retry(2, 300, fn ($e) => $this->isTransient($e), throw: false)
                ->get(config('envia.queries_url').'/shipments', $query);
        } catch (ConnectionException) {
            throw $this->fail('shipments', EnviaException::TIMEOUT, 'Envia no respondió a tiempo. Intenta de nuevo.', $started);
        }

        if ($response->status() === 401) {
            throw $this->unauthorized('shipments', $started);
        }

        $body = $response->json();

        if ($response->failed() || ! is_array($body) || ! is_array($body['data'] ?? null)) {
            throw $this->fail(
                'shipments',
                $response->serverError() ? EnviaException::SERVER : EnviaException::INVALID_RESPONSE,
                'Envia no devolvió la lista de envíos'.(is_array($body) && is_string($body['message'] ?? null) ? ': '.$body['message'] : '.'),
                $started,
                httpStatus: $response->status(),
            );
        }

        return array_values(array_filter($body['data'], 'is_array'));
    }

    /**
     * Sucursales de una paquetería que RECIBEN paquetes (type = 1, origen /
     * admisión), ordenadas por cercanía al C.P. Sin token.
     * GET {queries}/branches/{carrier}/{country}?zipcode=&type=1&limitBranches=
     * (docs.envia.com/reference/carrier-branches). Responde un arreglo sin
     * envoltura; branch_code es lo que espera la guía (origin.branchCode).
     *
     * @return array<int, array{code: string, name: string, address: string, postal_code: ?string, city: ?string, hours: ?string, distance_km: ?float}>
     */
    public function originBranches(string $carrier, string $postcode, int $limit = 15, ?string $country = null): array
    {
        $started = microtime(true);
        $country ??= config('envia.country');

        try {
            $response = $this->request()
                ->retry(2, 300, fn ($e) => $this->isTransient($e), throw: false)
                ->get(config('envia.queries_url').'/branches/'.rawurlencode($carrier).'/'.$country, [
                    'zipcode' => preg_replace('/\D/', '', $postcode),
                    'type' => 1,
                    'limitBranches' => $limit,
                ]);
        } catch (ConnectionException) {
            throw $this->fail('branches', EnviaException::TIMEOUT, 'Envia no respondió a tiempo. Intenta de nuevo.', $started);
        }

        $body = $response->json();

        if ($response->failed() || ! is_array($body) || ! array_is_list($body)) {
            throw $this->fail(
                'branches',
                $response->serverError() ? EnviaException::SERVER : EnviaException::INVALID_RESPONSE,
                'Envia no devolvió las sucursales'.(is_array($body) && is_string($body['message'] ?? null) ? ': '.$body['message'] : '.'),
                $started,
                httpStatus: $response->status(),
            );
        }

        return collect($body)
            ->filter(fn ($branch) => is_array($branch) && is_scalar($branch['branch_code'] ?? null) && trim((string) $branch['branch_code']) !== '')
            // Solo las que reciben paquetes del remitente.
            ->filter(fn (array $branch) => ($branch['address']['admission'] ?? true) !== false)
            ->map(function (array $branch) {
                $address = is_array($branch['address'] ?? null) ? $branch['address'] : [];
                $line = trim(implode(' ', array_filter([
                    is_scalar($address['street'] ?? null) ? (string) $address['street'] : null,
                    is_scalar($address['number'] ?? null) ? (string) $address['number'] : null,
                ])));

                return [
                    'code' => trim((string) $branch['branch_code']),
                    'name' => is_scalar($branch['reference'] ?? null) ? trim((string) $branch['reference']) : trim((string) $branch['branch_code']),
                    'address' => implode(', ', array_unique(array_filter([
                        $line ?: (is_string($address['address'] ?? null) ? $address['address'] : null),
                        is_string($address['locality'] ?? null) ? $address['locality'] : null,
                        is_string($address['city'] ?? null) ? $address['city'] : null,
                        is_scalar($address['postalCode'] ?? null) ? 'C.P. '.$address['postalCode'] : null,
                    ]))),
                    'postal_code' => is_scalar($address['postalCode'] ?? null) ? (string) $address['postalCode'] : null,
                    'city' => is_string($address['city'] ?? null) ? $address['city'] : null,
                    'hours' => $this->branchHours($branch['hours'] ?? null),
                    'distance_km' => is_numeric($branch['distance'] ?? null) ? round((float) $branch['distance'], 1) : null,
                ];
            })
            ->unique('code')
            ->values()
            ->all();
    }

    /**
     * El horario no tiene formato documentado: texto tal cual, o la lista
     * de entradas de texto unidas; si no, null (no se adivina).
     */
    private function branchHours(mixed $hours): ?string
    {
        if (is_string($hours) && trim($hours) !== '') {
            return trim($hours);
        }

        if (is_array($hours)) {
            $parts = collect($hours)->flatten()->filter(fn ($part) => is_scalar($part) && trim((string) $part) !== '')->map(fn ($part) => trim((string) $part));

            return $parts->isEmpty() ? null : mb_substr($parts->implode(' · '), 0, 300);
        }

        return null;
    }

    /**
     * Datos de un código postal: estado (con su clave de 2 letras en
     * state.code.2digit), ciudad (locality) y colonias (suburbs).
     * GET {geocodes}/zipcode/MX/44720 — sin token. Vacío si no existe.
     *
     * @return array<int, array<string, mixed>>
     */
    public function zipcode(string $postcode, ?string $country = null): array
    {
        $started = microtime(true);
        $postcode = preg_replace('/\D/', '', $postcode);
        $country ??= config('envia.country');

        if ($postcode === '') {
            return [];
        }

        try {
            $response = $this->request()
                ->retry(2, 300, fn ($e) => $this->isTransient($e), throw: false)
                ->get(config('envia.geocodes_url')."/zipcode/{$country}/{$postcode}");
        } catch (ConnectionException) {
            throw $this->fail('zipcode', EnviaException::TIMEOUT, 'No se pudo consultar el código postal. Intenta de nuevo.', $started);
        }

        $body = $response->json();

        if ($response->failed() || ! is_array($body)) {
            throw $this->fail('zipcode', EnviaException::INVALID_RESPONSE, 'No se pudo consultar el código postal.', $started, httpStatus: $response->status());
        }

        return array_values(array_filter($body, 'is_array'));
    }

    /**
     * true si apunta a los servidores de pruebas de Envia.
     */
    public function isSandbox(): bool
    {
        return str_contains((string) config('envia.base_url'), '-test.');
    }

    public function isConfigured(): bool
    {
        return filled(config('envia.token'));
    }

    /**
     * POST al API de Envíos y validación de "meta".
     *
     * @param  string[]|null  $metas  Valores de "meta" documentados para esta operación.
     * @return array<int, array<string, mixed>>
     */
    private function shipping(string $operation, string $path, array $payload, bool $mutating, ?array $metas = null): array
    {
        $started = microtime(true);

        $request = $this->authorized()->timeout($mutating ? config('envia.label_timeout') : config('envia.timeout'));

        // Solo las consultas se reintentan; generar/cancelar jamás.
        if (! $mutating) {
            $request = $request->retry(2, 500, fn ($e) => $this->isTransient($e), throw: false);
        }

        try {
            $response = $request->post(config('envia.base_url').$path, $payload);
        } catch (ConnectionException $exception) {
            $response = $exception;
        }

        return $this->interpret($operation, $response, $mutating, $metas, $started);
    }

    /**
     * Valida una respuesta del API de Envíos (HTTP, JSON, "meta", "data").
     *
     * @return array<int, array<string, mixed>>
     */
    private function interpret(string $operation, mixed $response, bool $mutating, ?array $metas, float $started): array
    {
        if (! $response instanceof Response) {
            // Tiempo agotado o sin conexión (en paralelo llega la excepción en lugar de la respuesta).
            throw $this->fail(
                $operation,
                EnviaException::TIMEOUT,
                $mutating
                    ? 'Envia no respondió a tiempo. La operación pudo haberse realizado: verifica en Envia antes de reintentar.'
                    : 'Envia no respondió a tiempo. Intenta de nuevo.',
                $started,
                ambiguous: $mutating,
            );
        }

        if ($response->status() === 401) {
            throw $this->unauthorized($operation, $started);
        }

        $body = $response->json();

        if (! is_array($body)) {
            // P. ej. una página HTML de error: con generar, la guía pudo crearse igual.
            throw $this->fail(
                $operation,
                $response->serverError() ? EnviaException::SERVER : EnviaException::INVALID_RESPONSE,
                $mutating
                    ? 'Envia respondió algo inesperado. La operación pudo haberse realizado: verifica en Envia antes de reintentar.'
                    : 'Envia respondió algo inesperado. Intenta de nuevo.',
                $started,
                httpStatus: $response->status(),
                ambiguous: $mutating,
            );
        }

        $meta = $body['meta'] ?? null;

        if ($meta === 'error' || ! is_string($meta)) {
            // meta = "error" → {error: {code, description, message}}; sin meta → {code, message, description, reference}.
            $error = $meta === 'error' && is_array($body['error'] ?? null) ? $body['error'] : $body;
            $code = isset($error['code']) && is_numeric($error['code']) ? (int) $error['code'] : null;

            throw $this->fail(
                $operation,
                EnviaException::API,
                $this->apiMessage($error),
                $started,
                apiCode: $code,
                httpStatus: $response->status(),
                ambiguous: $mutating && ! $response->successful(),
            );
        }

        if ($metas !== null && ! in_array($meta, $metas, true)) {
            throw $this->fail($operation, EnviaException::INVALID_RESPONSE, "Envia respondió \"{$meta}\" en lugar de una cotización.", $started, httpStatus: $response->status());
        }

        if (! is_array($body['data'] ?? null)) {
            throw $this->fail(
                $operation,
                EnviaException::INVALID_RESPONSE,
                $mutating
                    ? 'Envia respondió sin datos. La operación pudo haberse realizado: verifica en Envia antes de reintentar.'
                    : 'Envia respondió sin datos.',
                $started,
                httpStatus: $response->status(),
                ambiguous: $mutating,
            );
        }

        return array_values($body['data']);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->connectTimeout(config('envia.connect_timeout'))
            ->timeout(config('envia.timeout'));
    }

    private function authorized(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new EnviaException('Falta configurar ENVIA_TOKEN en el .env.', EnviaException::NOT_CONFIGURED);
        }

        return $this->request()->withToken((string) config('envia.token'));
    }

    private function ensureLabelsEnabled(): void
    {
        if (! config('envia.labels_enabled')) {
            throw new EnviaException(
                'La generación y cancelación de guías está desactivada (ENVIA_LABELS_ENABLED=false).',
                EnviaException::LABELS_DISABLED,
            );
        }

        // Etapa 4: solo pruebas. Comprar guías reales se habilita en una etapa posterior.
        if (! $this->isSandbox()) {
            throw new EnviaException(
                'Por ahora las guías solo se generan en el ambiente de pruebas de Envia (sandbox).',
                EnviaException::PRODUCTION_BLOCKED,
            );
        }
    }

    /**
     * true si se pueden comprar guías en este ambiente (interruptor
     * encendido y sandbox). No revisa el token.
     */
    public function labelsAllowed(): bool
    {
        return config('envia.labels_enabled') && $this->isSandbox();
    }

    /**
     * Fallos pasajeros que vale la pena reintentar en una consulta.
     */
    private function isTransient(mixed $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof RequestException && ($exception->response->serverError() || $exception->response->status() === 429));
    }

    private function apiMessage(array $error): string
    {
        $parts = array_unique(array_filter([
            is_string($error['description'] ?? null) ? trim($error['description']) : null,
            is_string($error['message'] ?? null) ? trim($error['message']) : null,
        ]));

        $code = isset($error['code']) && is_scalar($error['code']) ? " (código {$error['code']})" : '';

        return 'Envia: '.($parts ? implode(' — ', $parts) : 'error sin descripción').$code;
    }

    private function unauthorized(string $operation, float $started): EnviaException
    {
        return $this->fail(
            $operation,
            EnviaException::UNAUTHORIZED,
            'Envia rechazó el token. Revisa ENVIA_TOKEN y que sea del mismo ambiente (pruebas o real) que ENVIA_BASE_URL.',
            $started,
            httpStatus: 401,
        );
    }

    private function fail(
        string $operation,
        string $reason,
        string $message,
        float $started,
        ?int $apiCode = null,
        ?int $httpStatus = null,
        bool $ambiguous = false,
    ): EnviaException {
        Log::warning('envia.request_failed', [
            'operation' => $operation,
            'reason' => $reason,
            'api_code' => $apiCode,
            'http_status' => $httpStatus,
            'ambiguous' => $ambiguous,
            'sandbox' => $this->isSandbox(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'message' => mb_strimwidth($message, 0, 300, '…'),
        ]);

        return new EnviaException($message, $reason, $apiCode, $httpStatus, $ambiguous);
    }
}
