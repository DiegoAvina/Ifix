<?php

namespace App\Http\Controllers\Shipping;

use App\Http\Controllers\Controller;
use App\Models\Shipping\EnviaTrackingEvent;
use App\Services\Shipping\Envia\EnviaTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /webhooks/envia — avisos de rastreo de Envia (tipo simpleTracking,
 * evento "tracking.simple"). Lo llama el servidor de Envia, nunca el
 * navegador: va sin sesión ni CSRF (bootstrap/app.php) y su autenticidad
 * se comprueba con la firma (docs.envia.com/docs/webhooks):
 *
 *   X-Webhook-Signature = "v1=" . hex(HMAC-SHA256(secreto, "<timestamp>.<evento>.<cuerpo>"))
 *
 * sobre el cuerpo tal como llega. Envia espera un 2xx en menos de 8 s y
 * reintenta lo demás (hasta 8 veces, con el mismo X-Webhook-Id).
 *
 * El botón "Probar" del panel de Envia manda avisos SIN firma: aquí se
 * rechazan (401), igual que cualquier aviso que no venga de Envia.
 * Los registros nunca incluyen el secreto, la firma ni el cuerpo.
 */
class EnviaWebhookController extends Controller
{
    public const EVENT = 'tracking.simple';

    public function __construct(private readonly EnviaTrackingService $tracking) {}

    public function handle(Request $request): JsonResponse
    {
        $secret = (string) config('envia.webhook_secret');

        if ($secret === '') {
            Log::error('envia.webhook.not_configured');

            return response()->json(['error' => 'not configured'], 503);
        }

        $raw = $request->getContent();
        $event = (string) $request->header('X-Webhook-Event');
        $timestamp = (string) $request->header('X-Webhook-Timestamp');
        $webhookId = (string) $request->header('X-Webhook-Id');

        $reason = $this->invalidSignature($request, $secret, $raw, $event, $timestamp);

        if ($reason !== null) {
            Log::warning('envia.webhook.rejected', ['reason' => $reason, 'event' => mb_substr($event, 0, 40)]);

            return response()->json(['error' => 'invalid signature'], 401);
        }

        if ($event !== self::EVENT) {
            // Firmado por Envia, pero de otro tipo (p. ej. surcharge): aún no se procesa.
            Log::info('envia.webhook.ignored_event', ['event' => mb_substr($event, 0, 40)]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        $payload = json_decode($raw, true);
        $data = is_array($payload) ? ($payload['data'] ?? null) : null;
        $tracking = is_array($data) ? ($data['trackingNumber'] ?? null) : null;
        $status = is_array($data) ? ($data['status'] ?? null) : null;

        if ($webhookId === '' || ! is_scalar($tracking) || trim((string) $tracking) === '' || ! is_string($status) || trim($status) === '') {
            Log::warning('envia.webhook.malformed', ['webhook_id' => mb_substr($webhookId, 0, 100)]);

            // Firmado pero incompleto: reintentarlo no lo arregla.
            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $result = $this->tracking->record([
                'key' => 'wh:'.mb_substr($webhookId, 0, 180),
                'source' => EnviaTrackingEvent::WEBHOOK,
                'tracking_number' => mb_substr(trim((string) $tracking), 0, 100),
                'status' => mb_substr(trim($status), 0, 60),
                'description' => is_string($data['status_description'] ?? null) ? $data['status_description'] : null,
                'location' => is_string($data['location'] ?? null) ? mb_substr($data['location'], 0, 255) : null,
                'occurred_at' => $this->occurredAt($payload['created_at'] ?? null, $timestamp),
                'payload' => $payload,
            ]);
        } catch (Throwable $e) {
            Log::error('envia.webhook.failed', ['webhook_id' => mb_substr($webhookId, 0, 100), 'error' => $e::class]);

            // 500: Envia lo reintenta.
            return response()->json(['error' => 'not processed'], 500);
        }

        return response()->json(['received' => true, 'duplicate' => $result === null]);
    }

    /**
     * Motivo del rechazo, o null si la firma es válida y vigente.
     */
    private function invalidSignature(Request $request, string $secret, string $raw, string $event, string $timestamp): ?string
    {
        $signature = (string) $request->header('X-Webhook-Signature');

        if ($signature === '' || $timestamp === '' || $event === '') {
            return 'sin firma';
        }

        if (! ctype_digit($timestamp)) {
            return 'hora inválida';
        }

        $age = abs(now()->getTimestampMs() - (int) $timestamp) / 1000;

        if ($age > (int) config('envia.webhook_tolerance_seconds', 600)) {
            return 'aviso vencido';
        }

        // Si viene "Authorization: Bearer", debe ser el mismo secreto.
        $bearer = $request->bearerToken();

        if ($bearer !== null && ! hash_equals($secret, $bearer)) {
            return 'autorización inválida';
        }

        $expected = 'v1='.hash_hmac('sha256', $timestamp.'.'.$event.'.'.$raw, $secret);

        return hash_equals($expected, strtolower(trim($signature))) ? null : 'firma inválida';
    }

    private function occurredAt(mixed $createdAt, string $timestamp): Carbon
    {
        if (is_string($createdAt) && $createdAt !== '') {
            try {
                return Carbon::parse($createdAt)->utc();
            } catch (Throwable) {
                // usa la hora del aviso
            }
        }

        return Carbon::createFromTimestampMs((int) $timestamp)->utc();
    }
}
