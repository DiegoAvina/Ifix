<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\EnviaShipment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Lunar\Models\Order;

/**
 * Etapa 10: costos y rentabilidad de las guías (página "Envíos" del panel).
 * Solo lee lo guardado: nunca consulta a Envia.
 *
 *  - Cobrado al cliente: el envío actual del pedido (si se le quitó el
 *    envío, cuenta $0).
 *  - Costo Envia: lo que cobró Envia (total_price); si no se guardó, el
 *    precio cotizado (marcado como estimado).
 *  - Manejo: el costo de manejo guardado en la cotización de esa guía.
 *  - Margen = cobrado − (Envia + manejo). Solo para guías generadas.
 */
class ShipmentReport
{
    public const TIMEZONE = 'America/Mexico_City';

    /** Filtro de rastreo → estados oficiales (para consultas en la base). */
    public static function trackingStatuses(string $group): array
    {
        $all = array_keys(TrackingStatus::CATALOG);

        return match ($group) {
            'transit' => array_values(array_filter($all, fn (string $s) => TrackingStatus::confirmsPickup($s))),
            'review' => TrackingStatus::REVIEW,
            'delivered' => [TrackingStatus::DELIVERED],
            'pending' => array_values(array_filter($all, fn (string $s) => ! TrackingStatus::confirmsPickup($s) && ! TrackingStatus::needsReview($s) && ! TrackingStatus::isDelivered($s))),
            default => [],
        };
    }

    /**
     * Grupo de rastreo de una guía generada: pending (sin recolectar),
     * transit, delivered o review.
     */
    public static function trackingGroup(EnviaShipment $shipment): ?string
    {
        if (! $shipment->isGenerated()) {
            return null;
        }

        $status = $shipment->tracking_status;

        return match (true) {
            $shipment->delivered_at !== null || TrackingStatus::isDelivered($status) => 'delivered',
            filled($shipment->tracking_review) || ($status !== null && TrackingStatus::needsReview($status)) => 'review',
            TrackingStatus::confirmsPickup($status) => 'transit',
            default => 'pending',
        };
    }

    /**
     * @return array{charged: ?float, envia: ?float, envia_estimated: bool, handling: ?float, real_cost: ?float, margin: ?float}
     */
    public function row(EnviaShipment $shipment): array
    {
        $empty = ['charged' => null, 'envia' => null, 'envia_estimated' => false, 'handling' => null, 'real_cost' => null, 'margin' => null];

        if (! $shipment->isGenerated()) {
            return $empty;
        }

        $charged = $this->charged($shipment->order);
        $envia = $shipment->total_price ?? $shipment->quoted_price;
        $handling = round((float) ($shipment->quote?->handling_cost ?? 0), 2);
        $realCost = $envia === null ? null : round((float) $envia + $handling, 2);

        return [
            'charged' => $charged,
            'envia' => $envia === null ? null : round((float) $envia, 2),
            'envia_estimated' => $shipment->total_price === null && $envia !== null,
            'handling' => $handling,
            'real_cost' => $realCost,
            'margin' => $charged === null || $realCost === null ? null : round($charged - $realCost, 2),
        ];
    }

    /**
     * Totales de las guías generadas de la consulta (ya filtrada).
     *
     * @return array{count: int, envia: float, charged: float, handling: float, margin: float, average: ?float, losses: int, review: int, carriers: array<int, array{carrier: string, count: int, envia: float, charged: float, margin: float}>}
     */
    public function summary(Builder $query): array
    {
        $rows = $this->generatedRows($query);

        $carriers = $rows->groupBy('carrier')
            ->map(fn (Collection $group, string $carrier) => [
                'carrier' => $carrier,
                'count' => $group->count(),
                'envia' => round($group->sum('envia'), 2),
                'charged' => round($group->sum('charged'), 2),
                'margin' => round($group->sum('margin'), 2),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();

        return [
            'count' => $rows->count(),
            'envia' => round($rows->sum('envia'), 2),
            'charged' => round($rows->sum('charged'), 2),
            'handling' => round($rows->sum('handling'), 2),
            'margin' => round($rows->sum('margin'), 2),
            'average' => $rows->isEmpty() ? null : round($rows->avg('margin'), 2),
            'losses' => $rows->filter(fn (array $r) => $r['margin'] < 0)->count(),
            'review' => $rows->where('group', 'review')->count(),
            'carriers' => $carriers,
        ];
    }

    /**
     * Filas para el CSV: solo la referencia del pedido, sin datos del cliente.
     *
     * @return iterable<int, array<int, string|float|null>>
     */
    public function csvRows(Builder $query): iterable
    {
        yield ['Fecha', 'Pedido', 'Paquetería', 'Servicio', 'Guía', 'Estado', 'Rastreo', 'Entrega', 'Ambiente', 'Cobrado al cliente', 'Costo Envia', 'Costo Envia estimado', 'Manejo', 'Costo real', 'Margen'];

        foreach ((clone $query)->with(['order', 'quote'])->orderBy('id')->lazy(200) as $shipment) {
            $row = $this->row($shipment);

            yield [
                $shipment->created_at?->copy()->timezone(self::TIMEZONE)->format('Y-m-d H:i'),
                $shipment->order?->reference ?? $shipment->order_reference ?? '#'.$shipment->order_id,
                $shipment->option['carrierDescription'] ?? $shipment->carrier,
                $shipment->option['serviceDescription'] ?? $shipment->service,
                $shipment->tracking_number,
                $shipment->statusLabel(),
                $shipment->isGenerated() ? TrackingStatus::label($shipment->tracking_status) : null,
                $shipment->isGenerated() ? (filled($shipment->origin_branch['code'] ?? null) ? 'Sucursal '.$shipment->origin_branch['code'] : 'Recolección') : null,
                $shipment->sandbox ? 'Pruebas' : 'Real',
                $row['charged'],
                $row['envia'],
                $row['envia_estimated'] ? 'sí' : 'no',
                $row['handling'],
                $row['real_cost'],
                $row['margin'],
            ];
        }
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function generatedRows(Builder $query): Collection
    {
        return (clone $query)
            ->where('status', EnviaShipment::GENERATED)
            ->with(['order', 'quote'])
            ->get()
            ->map(fn (EnviaShipment $shipment) => [
                'carrier' => (string) ($shipment->option['carrierDescription'] ?? ucfirst($shipment->carrier)),
                'group' => self::trackingGroup($shipment),
                ...$this->row($shipment),
            ])
            ->map(fn (array $r) => [...$r, 'envia' => $r['envia'] ?? 0.0, 'charged' => $r['charged'] ?? 0.0, 'margin' => $r['margin'] ?? 0.0]);
    }

    private function charged(?Order $order): ?float
    {
        if (! $order) {
            return null;
        }

        $total = $order->shipping_total;

        return round(is_object($total) && method_exists($total, 'decimal') ? (float) $total->decimal() : ((int) $total) / 100, 2);
    }
}
