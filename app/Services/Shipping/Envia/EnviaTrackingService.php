<?php

namespace App\Services\Shipping\Envia;

use App\Exceptions\Shipping\EnviaException;
use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\EnviaTrackingEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lunar\Models\Order;

/**
 * Etapa 7: aplica los avisos de rastreo a las guías de IFIX.
 *
 * Reglas:
 *  - Cada aviso se guarda una sola vez (event_key único).
 *  - Nunca retrocede: un aviso más viejo que el estado actual se guarda
 *    como historial ("old") sin cambiar la guía; nada reemplaza "Entregado".
 *  - Cambios al pedido (decisión D y etapa 7):
 *      recolectado o en tránsito  → "Enviado" (solo desde "Pago recibido");
 *      "Delivered"                → "Entregado" (desde pagado o enviado).
 *    En cualquier otro estado del pedido no se cambia: va a revisión.
 *  - Cuando el rastreo hace uno de esos cambios, se avisa al cliente por
 *    correo (CustomerShipmentNotifier, etapa 8). Las incidencias no.
 *  - Estados de alerta o no documentados → tracking_review (sin tocar
 *    pedido, pagos ni reembolsos).
 */
class EnviaTrackingService
{
    public const ORDER_PAID = 'payment-received';

    public const ORDER_DISPATCHED = 'dispatched';

    public const ORDER_DELIVERED = 'delivered';

    /** Estados de pedido desde los que se puede pasar a "Entregado". */
    public const DELIVERABLE_ORDER_STATUSES = [self::ORDER_PAID, self::ORDER_DISPATCHED];

    /** Guías por consulta a /ship/generaltrack/ (Envia limita cuántas: error 1129). */
    public const BATCH = 10;

    public function __construct(
        private readonly EnviaClient $client,
        private readonly CustomerShipmentNotifier $customers,
    ) {}

    /**
     * Registra y aplica un aviso. Devuelve el evento, o null si ya se había recibido.
     *
     * @param  array{key: string, source: string, tracking_number: string, status: string, description?: ?string, location?: ?string, occurred_at?: ?Carbon, payload?: ?array}  $event
     */
    public function record(array $event): ?EnviaTrackingEvent
    {
        try {
            return DB::transaction(fn () => $this->apply($event));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    private function apply(array $event): ?EnviaTrackingEvent
    {
        if (EnviaTrackingEvent::query()->where('event_key', $event['key'])->exists()) {
            return null;
        }

        $tracking = trim($event['tracking_number']);
        $status = trim($event['status']);
        $official = TrackingStatus::normalize($status) ?? $status;
        $occurredAt = $event['occurred_at'] ?? now();

        $shipment = EnviaShipment::query()
            ->where('tracking_number', $tracking)
            ->where('status', EnviaShipment::GENERATED)
            ->latest('id')
            ->lockForUpdate()
            ->first();

        $record = new EnviaTrackingEvent([
            'event_key' => $event['key'],
            'envia_shipment_id' => $shipment?->id,
            'tracking_number' => $tracking,
            'source' => $event['source'],
            'status' => $official,
            'status_description' => $event['description'] ?? null,
            'location' => $event['location'] ?? null,
            'occurred_at' => $occurredAt,
            'payload' => $event['payload'] ?? null,
        ]);

        if (! $shipment) {
            $record->result = EnviaTrackingEvent::UNMATCHED;
            $record->note = 'La guía no corresponde a una guía generada en IFIX.';
            $record->save();

            Log::info('envia.tracking.unmatched', ['source' => $event['source'], 'status' => $official]);

            return $record;
        }

        if (! $this->isNewer($shipment, $official, $occurredAt)) {
            $record->result = EnviaTrackingEvent::OLD;
            $record->note = $shipment->delivered_at
                ? 'La guía ya está entregada; el aviso queda solo como historial.'
                : 'Llegó después de un estado más reciente; no cambia la guía.';
            $record->save();

            return $record;
        }

        $shipment->tracking_status = $official;
        $shipment->tracking_status_at = $occurredAt;
        $shipment->addEvent('Rastreo: '.TrackingStatus::label($official).($event['source'] === EnviaTrackingEvent::POLL ? ' (consulta)' : ''));

        $record->result = EnviaTrackingEvent::APPLIED;

        if (TrackingStatus::needsReview($official)) {
            $record->result = EnviaTrackingEvent::REVIEW;
            $shipment->tracking_review = TrackingStatus::isKnown($official)
                ? 'Envia reporta "'.TrackingStatus::label($official).'". Revisa el envío y, si hace falta, contacta al cliente.'
                : "Envia reporta un estado no documentado (\"{$official}\"). Revísalo en Envia.";
        } elseif (TrackingStatus::isDelivered($official)) {
            $shipment->delivered_at = $occurredAt;
            $shipment->tracking_review = null;
            $record->note = $this->markOrderDelivered($shipment);

            if ($record->note !== null) {
                $record->result = EnviaTrackingEvent::REVIEW;
                $shipment->tracking_review = $record->note;
            }
        } else {
            $shipment->tracking_review = null;

            if (TrackingStatus::confirmsPickup($official)) {
                $record->note = $this->markOrderDispatched($shipment);

                if ($record->note !== null) {
                    $record->result = EnviaTrackingEvent::REVIEW;
                    $shipment->tracking_review = $record->note;
                }
            }
        }

        $shipment->save();
        $record->save();

        Log::info('envia.tracking.applied', [
            'shipment_id' => $shipment->id,
            'source' => $event['source'],
            'status' => $official,
            'result' => $record->result,
        ]);

        return $record;
    }

    /**
     * Más reciente por fecha, o misma fecha con más avance. Nada reemplaza "Entregado".
     */
    private function isNewer(EnviaShipment $shipment, string $status, Carbon $occurredAt): bool
    {
        if ($shipment->delivered_at !== null) {
            return false;
        }

        if ($shipment->tracking_status_at === null) {
            return true;
        }

        if ($occurredAt->gt($shipment->tracking_status_at)) {
            return true;
        }

        return $occurredAt->eq($shipment->tracking_status_at)
            && TrackingStatus::rank($status) > TrackingStatus::rank($shipment->tracking_status);
    }

    /**
     * Decisión D: la paquetería recogió el paquete → el pedido pasa de
     * "Pago recibido" a "Enviado" y se avisa al cliente (etapa 8; los mailers
     * de Lunar solo salen desde el panel, por eso se manda aquí).
     * Devuelve el motivo si no se pudo (va a revisión).
     */
    private function markOrderDispatched(EnviaShipment $shipment): ?string
    {
        $order = Order::query()->lockForUpdate()->find($shipment->order_id);

        if (! $order) {
            return 'Recolectado, pero el pedido ya no existe.';
        }

        if (in_array($order->status, [self::ORDER_DISPATCHED, self::ORDER_DELIVERED], true)) {
            return null;
        }

        if ($order->status !== self::ORDER_PAID) {
            return "La paquetería ya tiene el paquete, pero el pedido está en \"{$order->status}\": no se cambió. Revísalo.";
        }

        $order->status = self::ORDER_DISPATCHED;
        $order->save();

        // Etapa 8: solo cuando el rastreo hizo el cambio (no se repite si
        // alguien ya lo cambió en el panel).
        $this->customers->notify($shipment, $order, CustomerShipmentNotifier::DISPATCHED);

        return null;
    }

    /**
     * Pasa el pedido a "Entregado". Devuelve el motivo si no se pudo (va a revisión).
     */
    private function markOrderDelivered(EnviaShipment $shipment): ?string
    {
        $order = Order::query()->lockForUpdate()->find($shipment->order_id);

        if (! $order) {
            return 'Entregado, pero el pedido ya no existe.';
        }

        if ($order->status === self::ORDER_DELIVERED) {
            return null;
        }

        if (! in_array($order->status, self::DELIVERABLE_ORDER_STATUSES, true)) {
            return "Envia reporta la entrega, pero el pedido está en \"{$order->status}\": no se cambió. Revísalo.";
        }

        $order->status = self::ORDER_DELIVERED;
        $order->save();

        $this->customers->notify($shipment, $order, CustomerShipmentNotifier::DELIVERED);

        return null;
    }

    /**
     * Respaldo: consulta en Envia las guías no entregadas que no se han
     * revisado en las últimas horas (o las indicadas). Solo lectura en Envia.
     *
     * @param  string[]  $trackingNumbers  Guías específicas (ignora el intervalo).
     * @return array{checked: int, applied: int, unchanged: int, missing: int, errors: string[]}
     */
    public function poll(array $trackingNumbers = [], int $limit = 20): array
    {
        $summary = ['checked' => 0, 'applied' => 0, 'unchanged' => 0, 'missing' => 0, 'errors' => []];

        $shipments = $this->due($trackingNumbers, $limit);

        if ($shipments->isEmpty()) {
            return $summary;
        }

        foreach ($shipments->chunk(self::BATCH) as $batch) {
            try {
                $items = $this->client->track($batch->pluck('tracking_number')->all());
            } catch (EnviaException $e) {
                $summary['errors'][] = $e->getMessage();

                continue;
            }

            $byTracking = collect($items)
                ->filter(fn ($item) => is_array($item) && is_string($item['trackingNumber'] ?? null))
                ->keyBy(fn ($item) => trim($item['trackingNumber']));

            foreach ($batch as $shipment) {
                $summary['checked']++;
                EnviaShipment::query()->whereKey($shipment->id)->update(['tracked_at' => now()]);

                $item = $byTracking->get($shipment->tracking_number);

                if (! $item || ! is_string($item['status'] ?? null) || trim($item['status']) === '') {
                    $summary['missing']++;

                    continue;
                }

                // Mismo estado que ya tiene (p. ej. llegó por webhook): nada que registrar.
                if ((TrackingStatus::normalize($item['status']) ?? trim($item['status'])) === $shipment->tracking_status) {
                    $summary['unchanged']++;

                    continue;
                }

                $event = $this->record($this->fromTrack($item));

                $event !== null && in_array($event->result, [EnviaTrackingEvent::APPLIED, EnviaTrackingEvent::REVIEW], true)
                    ? $summary['applied']++
                    : $summary['unchanged']++;
            }
        }

        return $summary;
    }

    /**
     * @return Collection<int, EnviaShipment>
     */
    private function due(array $trackingNumbers, int $limit): Collection
    {
        $query = EnviaShipment::query()->inTransit()->orderBy('tracked_at')->orderBy('id');

        if ($trackingNumbers !== []) {
            return $query->whereIn('tracking_number', $trackingNumbers)->get();
        }

        $cutoff = now()->subHours(max(1, (int) config('envia.tracking_interval_hours', 2)));

        return $query
            ->where(fn ($q) => $q->whereNull('tracked_at')->orWhere('tracked_at', '<', $cutoff))
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Convierte una respuesta de /ship/generaltrack/ en aviso. Solo se
     * guardan los datos de rastreo: la respuesta también trae nombre,
     * teléfono, correo y dirección del destinatario, que no se copian.
     */
    private function fromTrack(array $item): array
    {
        $tracking = trim($item['trackingNumber']);
        $status = trim($item['status']);
        $history = array_values(array_filter($item['eventHistory'] ?? [], 'is_array'));
        $last = $history === [] ? null : $history[array_key_last($history)];

        return [
            'key' => 'track:'.$tracking.':'.(TrackingStatus::normalize($status) ?? $status),
            'source' => EnviaTrackingEvent::POLL,
            'tracking_number' => $tracking,
            'status' => $status,
            'description' => is_string($last['event'] ?? null) ? $last['event'] : null,
            'location' => is_string($last['location'] ?? null) ? mb_substr($last['location'], 0, 255) : null,
            // La hora de la consulta: las fechas del historial vienen en la
            // zona de cada paquetería y no se pueden comparar con las del webhook.
            'occurred_at' => now(),
            'payload' => [
                'status' => $status,
                'deliveredAt' => $item['deliveredAt'] ?? null,
                'shippedAt' => $item['shippedAt'] ?? null,
                'estimatedDelivery' => $item['estimatedDelivery'] ?? null,
                'eventHistory' => array_map(fn (array $e) => [
                    'event' => $e['event'] ?? null,
                    'description' => $e['description'] ?? null,
                    'location' => $e['location'] ?? null,
                    'date' => $e['date'] ?? null,
                ], $history),
            ],
        ];
    }
}
