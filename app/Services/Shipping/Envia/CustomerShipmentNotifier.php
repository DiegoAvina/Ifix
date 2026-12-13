<?php

namespace App\Services\Shipping\Envia;

use App\Mail\Orders\OrderDelivered;
use App\Mail\Orders\OrderDispatched;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Lunar\Models\Order;
use Throwable;

/**
 * Etapa 8: avisa al cliente por correo cuando el rastreo de Envia cambia su
 * pedido a "Enviado" (la paquetería recogió el paquete) o "Entregado".
 *
 * Reglas:
 *  - Solo lo llama el rastreo cuando él mismo cambió el estado del pedido
 *    (si alguien lo cambió en el panel, no se repite).
 *  - Un solo correo de cada tipo por guía (customer_*_notified_at).
 *  - Nunca con guías del sandbox ni con el interruptor apagado.
 *  - Las incidencias no se avisan: van a revisión del personal.
 *  - En cola y después del commit. Nunca lanza: el rastreo ya se aplicó.
 *    No guarda la guía (lo hace quien llama) ni registra el correo del
 *    cliente en los logs.
 */
class CustomerShipmentNotifier
{
    public const DISPATCHED = 'dispatched';

    public const DELIVERED = 'delivered';

    private const NOTICES = [
        self::DISPATCHED => ['column' => 'customer_dispatched_notified_at', 'label' => 'Enviado', 'mail' => OrderDispatched::class],
        self::DELIVERED => ['column' => 'customer_delivered_notified_at', 'label' => 'Entregado', 'mail' => OrderDelivered::class],
    ];

    public function notify(EnviaShipment $shipment, Order $order, string $type): void
    {
        $notice = self::NOTICES[$type] ?? null;

        if (! $notice || $shipment->{$notice['column']} !== null) {
            return;
        }

        try {
            if ($shipment->sandbox) {
                $shipment->addEvent("Aviso al cliente \"{$notice['label']}\" no enviado: guía de pruebas (sandbox).");

                return;
            }

            if (! EnviaSetting::current()->notify_customers) {
                $shipment->addEvent("Aviso al cliente \"{$notice['label']}\" no enviado: \"Avisar al cliente por correo\" está apagado.");

                return;
            }

            $recipient = self::recipient($order);

            if (! $recipient) {
                Log::warning('envia.customer_notice.no_recipient', ['shipment_id' => $shipment->id, 'type' => $type]);
                $shipment->addEvent("Aviso al cliente \"{$notice['label']}\" no enviado: el pedido no tiene correo.");

                return;
            }

            Mail::to($recipient)->queue((new $notice['mail']($order))->afterCommit());

            $shipment->{$notice['column']} = now();
            $shipment->addEvent("Aviso al cliente por correo: \"{$notice['label']}\".");

            Log::info('envia.customer_notice.queued', ['shipment_id' => $shipment->id, 'type' => $type]);
        } catch (Throwable $exception) {
            Log::error('envia.customer_notice.failed', ['shipment_id' => $shipment->id, 'type' => $type, 'error' => $exception::class]);
            $shipment->addEvent("No se pudo mandar el aviso al cliente \"{$notice['label']}\". Avísale desde el panel si hace falta.");
        }
    }

    /**
     * Mismo destinatario que el aviso de pago (PaymentConfirmationMailer).
     */
    public static function recipient(Order $order): ?string
    {
        $email = $order->billingAddress?->contact_email
            ?? $order->shippingAddress?->contact_email
            ?? $order->user?->email;

        return filled($email) ? (string) $email : null;
    }
}
