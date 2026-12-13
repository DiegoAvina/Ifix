<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\EnviaPreparation;
use App\Models\Shipping\EnviaShipment;
use Lunar\Models\Order;

/**
 * Resumen del envío de un pedido en lenguaje simple, para el bloque "Envío"
 * del panel: en qué paso va, qué sigue (con el botón que lo hace) y los
 * datos que el personal necesita a la mano.
 *
 * Solo lee lo guardado (pedido, preparación, guía y rastreo): nunca consulta
 * a Envia. Los botones son las acciones del encabezado del pedido
 * (ManageOrderExtension), que siguen validando por su cuenta.
 */
class OrderShippingOverview
{
    /** Estados del pedido que todavía esperan el pago. */
    private const UNPAID = ['awaiting-payment', 'payment-offline', 'payment-review'];

    public function __construct(private readonly ShippingFixLinks $links) {}

    /**
     * @return array{
     *     steps: array<int, array{label: string, state: string}>,
     *     next: array{tone: string, title: string, text: ?string, action: ?string, action_label: ?string, url: ?string},
     *     problems: string[],
     *     links: array<int, array{label: string, url: string}>,
     *     facts: array<int, array{label: string, value: string, copy?: bool}>,
     *     sandbox: bool,
     * }
     */
    public function forOrder(Order $order, ?EnviaPreparation $preparation, ?EnviaShipment $shipment): array
    {
        $active = $shipment && in_array($shipment->status, EnviaShipment::ACTIVE, true) ? $shipment : null;
        $paid = ! in_array($order->status, [...self::UNPAID, 'cancelled'], true) || $active !== null;
        $tracking = $active?->tracking_status;
        // Recolectado: el rastreo ya pasó de "Recolectado" o el pedido quedó "Enviado".
        $pickedUp = $active?->isGenerated() && (TrackingStatus::rank($tracking) >= 3 || in_array($order->status, ['dispatched', 'delivered'], true));
        $delivered = (bool) $active?->isGenerated() && ($active->delivered_at !== null || TrackingStatus::isDelivered($tracking));
        $pickedUp = (bool) $pickedUp;

        $reached = match (true) {
            $delivered => 6,
            $pickedUp => 4,
            (bool) $active?->isGenerated() => 3,
            $preparation?->status === EnviaPreparation::READY => 2,
            $paid => 1,
            default => 0,
        };

        $next = $this->next($order, $preparation, $shipment, $active, $paid, $pickedUp, $delivered);
        $problem = in_array($next['tone'], ['warning', 'danger'], true);

        $steps = collect(['Pago recibido', 'Paquetería elegida', 'Guía comprada', 'Entregado a la paquetería', 'En camino', 'Entregado al cliente'])
            ->map(fn (string $label, int $i) => [
                'label' => $label,
                'state' => match (true) {
                    $i < $reached || ($i === 5 && $delivered) => 'done',
                    $i === $reached => $problem ? 'problem' : 'current',
                    default => 'todo',
                },
            ])->all();

        $problems = match (true) {
            $active?->needsVerification() => [],
            $active !== null => array_filter([$active->tracking_review]),
            $shipment?->status === EnviaShipment::FAILED => array_filter([$shipment->error_message]),
            default => $preparation?->review_reasons ?? [],
        };

        return [
            'steps' => $steps,
            'next' => $next,
            'problems' => array_values($problems),
            'links' => $preparation?->review_reasons && ! $active
                ? $this->links->forOrder($order, $preparation->review_reasons)
                : [],
            'facts' => $this->facts($preparation, $active),
            'sandbox' => (bool) $active?->sandbox,
        ];
    }

    private function next(Order $order, ?EnviaPreparation $preparation, ?EnviaShipment $shipment, ?EnviaShipment $active, bool $paid, bool $pickedUp, bool $delivered): array
    {
        $say = fn (string $tone, string $title, ?string $text = null, ?string $action = null, ?string $actionLabel = null, ?string $url = null) => [
            'tone' => $tone, 'title' => $title, 'text' => $text, 'action' => $action, 'action_label' => $actionLabel, 'url' => $url,
        ];

        if ($active?->needsVerification()) {
            return $say('warning', 'Revisa si la guía se compró',
                'Envia no confirmó si creó la guía (pudo cobrarse). Antes de intentar otra, búscala en Envia.',
                'envia_verify', 'Revisar en Envia');
        }

        if ($active && ! $active->isGenerated()) {
            return $say('info', 'Comprando la guía…', 'Espera unos segundos y recarga la página.');
        }

        if ($active) {
            if ($delivered) {
                return $say('success', 'Entregado',
                    $active->delivered_at ? 'El cliente lo recibió el '.$active->delivered_at->timezone(config('app.timezone'))->format('d/m/Y H:i').'.' : 'La paquetería confirmó la entrega.');
            }

            if ($active->tracking_review) {
                return $say('warning', 'Revisa el rastreo', 'La paquetería reportó algo fuera de lo normal (abajo). Contáctala si hace falta.',
                    'envia_shipments', 'Ver rastreo');
            }

            if ($pickedUp) {
                return $say('success', 'En camino',
                    'Estado: '.TrackingStatus::label($active->tracking_status).'. No tienes que hacer nada: el rastreo se actualiza solo.');
            }

            return $say('primary', 'Imprime la etiqueta y entrega el paquete',
                $active->handoffInstructions(),
                $active->hasLabel() ? 'envia_label_pdf' : null, 'Imprimir etiqueta',
                $active->hasLabel() ? route('admin.envia.label', $active) : null);
        }

        if ($order->status === 'cancelled') {
            return $say('gray', 'Pedido cancelado', 'No se envía.');
        }

        if (! $order->shippingAddress) {
            return $say('gray', 'Sin dirección de envío', 'Este pedido no se manda por paquetería.');
        }

        if (! $paid) {
            return $say('gray', 'Esperando el pago', 'Cuando se pague, el sistema elige la caja y la paquetería solo.');
        }

        if ($shipment?->status === EnviaShipment::FAILED && $preparation?->status === EnviaPreparation::READY) {
            return $say('danger', 'La guía no se generó', 'Envia rechazó la compra (motivo abajo). No se cobró. Puedes intentarlo de nuevo.',
                'envia_label', 'Intentar de nuevo');
        }

        return match ($preparation?->status) {
            null => $say('primary', 'Elige la paquetería', 'El sistema elige caja, cotiza y escoge la paquetería. No compra nada.',
                'envia_preparation', 'Preparar envío'),
            EnviaPreparation::PENDING, EnviaPreparation::QUOTING => $say('info', 'Eligiendo paquetería…', 'Se hace sola en unos segundos. Recarga la página.'),
            EnviaPreparation::READY => $say('primary', 'Todo listo: compra la guía',
                ($o = $preparation->selected_option)
                    ? sprintf('%s · %s · $%s%s', $o['carrierDescription'], $o['serviceDescription'], number_format($o['totalPrice'], 2), ($o['deliveryEstimate'] ?? null) ? ' · '.$o['deliveryEstimate'] : '')
                    : null,
                'envia_label', 'Comprar guía'),
            EnviaPreparation::NEEDS_VERIFICATION => $say('warning', 'Falta pesar y medir productos',
                'Hay pesos estimados. Pésalos, guarda los datos y márcalos como verificados; luego vuelve a preparar.',
                'envia_preparation', 'Volver a preparar'),
            EnviaPreparation::FAILED => $say('danger', 'No se pudo cotizar', $preparation->error_message ?: 'Se reintentará solo.',
                'envia_preparation', 'Intentar de nuevo'),
            EnviaPreparation::SKIPPED => $say('gray', 'No aplica', $preparation->review_reasons[0] ?? null),
            default => $say('warning', 'Corrige esto antes de comprar la guía',
                'Usa los botones de abajo y luego vuelve a preparar.',
                'envia_preparation', 'Volver a preparar'),
        };
    }

    /**
     * @return array<int, array{label: string, value: string, copy?: bool}>
     */
    private function facts(?EnviaPreparation $preparation, ?EnviaShipment $active): array
    {
        $kg = fn ($value) => (rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.') ?: '0').' kg';

        if ($active) {
            return array_values(array_filter([
                $active->tracking_number ? ['label' => 'Número de guía', 'value' => $active->tracking_number, 'copy' => true] : null,
                ['label' => 'Paquetería', 'value' => ($active->option['carrierDescription'] ?? $active->carrier).' · '.($active->option['serviceDescription'] ?? $active->service)],
                ['label' => 'Costo de la guía', 'value' => '$'.number_format((float) ($active->total_price ?? $active->quoted_price), 2)],
                $active->isGenerated() ? ['label' => 'Rastreo', 'value' => TrackingStatus::label($active->tracking_status)] : null,
                ($n = $active->customerNoticesSummary()) ? ['label' => 'Correos al cliente', 'value' => $n] : null,
            ]));
        }

        if (! $preparation) {
            return [];
        }

        return array_values(array_filter([
            ($o = $preparation->selected_option) ? ['label' => 'Paquetería', 'value' => $o['carrierDescription'].' · '.$o['serviceDescription'].' · $'.number_format($o['totalPrice'], 2)] : null,
            $preparation->box ? ['label' => 'Caja', 'value' => $preparation->box->name.' · '.$kg($preparation->weight_kg)] : null,
        ]));
    }
}
