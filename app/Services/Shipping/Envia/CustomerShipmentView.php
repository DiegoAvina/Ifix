<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\EnviaTrackingEvent;
use Illuminate\Support\Carbon;
use Lunar\Models\Order;

/**
 * Etapa 9: lo que el cliente ve del envío en "Mis pedidos" y en el detalle
 * del pedido. Solo lee lo que ya guardó el rastreo: nunca consulta a Envia.
 *
 * Nunca incluye costos, caja, peso, sucursal de origen, notas de revisión,
 * bitácora, intentos fallidos ni textos de la paquetería: solo paquetería,
 * número de guía, enlace https y un avance simplificado en español.
 *
 * Las guías de pruebas (sandbox) solo se muestran en el entorno local, con
 * la marca "Guía de prueba"; en producción nunca.
 *
 * Quien llama ya verificó que el pedido es del cliente.
 */
class CustomerShipmentView
{
    /** Estados del pedido en los que se muestra el bloque "Envío". */
    public const ORDER_STATUSES = [
        EnviaTrackingService::ORDER_PAID,
        EnviaTrackingService::ORDER_DISPATCHED,
        EnviaTrackingService::ORDER_DELIVERED,
    ];

    public const STEPS = [
        'preparing' => 'Preparando tu pedido',
        'in_transit' => 'En camino',
        'out_for_delivery' => 'En reparto',
        'delivered' => 'Entregado',
    ];

    public const REVIEW_MESSAGE = 'Estamos revisando tu envío y te contactaremos.';

    /**
     * Bloque de envío por pedido (null si no aplica).
     *
     * @param  iterable<Order>  $orders
     * @return array<int, array<string, mixed>|null>
     */
    public function forOrders(iterable $orders): array
    {
        $orders = collect($orders)->keyBy('id');

        if ($orders->isEmpty()) {
            return [];
        }

        $shipments = $this->visibleShipments()
            ->whereIn('order_id', $orders->keys())
            ->with('trackingEvents')
            ->orderByDesc('id')
            ->get()
            ->unique('order_id')
            ->keyBy('order_id');

        return $orders->map(fn (Order $order) => $this->build($order, $shipments->get($order->id)))->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forOrder(Order $order): ?array
    {
        return $this->forOrders([$order])[$order->id] ?? null;
    }

    private function visibleShipments()
    {
        return EnviaShipment::query()
            ->where('status', EnviaShipment::GENERATED)
            ->whereNotNull('tracking_number')
            ->when(! app()->environment('local'), fn ($query) => $query->where('sandbox', false));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function build(Order $order, ?EnviaShipment $shipment): ?array
    {
        if (! in_array($order->status, self::ORDER_STATUSES, true)) {
            return null;
        }

        if (! $shipment) {
            // Sin guía: solo "preparando" mientras está pagado. Si el pedido
            // ya se envió por otro medio, basta con su estado.
            return $order->status === EnviaTrackingService::ORDER_PAID
                ? ['state' => 'preparing', 'headline' => self::STEPS['preparing'], 'tracking' => null, 'steps' => [], 'review' => null, 'test' => false]
                : null;
        }

        $events = $shipment->trackingEvents
            ->filter(fn (EnviaTrackingEvent $e) => $e->envia_shipment_id === $shipment->id && $e->result !== EnviaTrackingEvent::UNMATCHED)
            ->sortBy(fn (EnviaTrackingEvent $e) => [$e->occurred_at?->getTimestamp() ?? 0, $e->id])
            ->values();

        $status = $shipment->tracking_status;
        $delivered = $shipment->delivered_at !== null || TrackingStatus::isDelivered($status);
        $reached = [
            'preparing' => true,
            'in_transit' => $delivered || TrackingStatus::confirmsPickup($status),
            'out_for_delivery' => $delivered || $this->isOutForDelivery($status),
            'delivered' => $delivered,
        ];

        // Un paso posterior implica los anteriores (un aviso pudo perderse).
        $current = collect(array_keys(self::STEPS))->last(fn (string $key) => $reached[$key]);

        $steps = [];
        $done = true;
        foreach (self::STEPS as $key => $label) {
            $event = match ($key) {
                'preparing' => null,
                'in_transit' => $events->first(fn (EnviaTrackingEvent $e) => TrackingStatus::confirmsPickup($e->status)),
                'out_for_delivery' => $events->first(fn (EnviaTrackingEvent $e) => $this->isOutForDelivery($e->status)),
                'delivered' => $events->first(fn (EnviaTrackingEvent $e) => TrackingStatus::isDelivered($e->status)),
            };

            $steps[] = [
                'key' => $key,
                'label' => $label,
                'done' => $done,
                'current' => $key === $current,
                'at' => $done ? $this->localTime(match ($key) {
                    'preparing' => $shipment->completed_at ?? $shipment->created_at,
                    'delivered' => $shipment->delivered_at ?? $event?->occurred_at,
                    default => $event?->occurred_at,
                }) : null,
                'location' => $done ? $this->location($event?->location) : null,
            ];

            if ($key === $current) {
                $done = false;
            }
        }

        $review = ! $delivered && (filled($shipment->tracking_review) || ($status !== null && TrackingStatus::needsReview($status)))
            ? self::REVIEW_MESSAGE
            : null;

        return [
            'state' => $review ? 'review' : $current,
            'headline' => $review ? 'Revisando tu envío' : self::STEPS[$current],
            'tracking' => $shipment->trackingForCustomer(),
            'steps' => $steps,
            'review' => $review,
            'test' => (bool) $shipment->sandbox,
        ];
    }

    private function isOutForDelivery(?string $status): bool
    {
        return $status !== null
            && ! TrackingStatus::needsReview($status)
            && ! TrackingStatus::isDelivered($status)
            && TrackingStatus::rank($status) >= TrackingStatus::rank('Out for Delivery');
    }

    private function localTime(?Carbon $at): ?Carbon
    {
        return $at?->copy()->timezone('America/Mexico_City');
    }

    /** Ciudad que informa la paquetería, sin datos raros ni demasiado larga. */
    private function location(?string $location): ?string
    {
        $location = trim((string) $location);

        return $location === '' ? null : mb_substr(strip_tags($location), 0, 80);
    }
}
