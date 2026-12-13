<?php

namespace App\Services\Shipping\Envia;

use App\Mail\Orders\StaffShipmentInstructions;
use App\Models\Shipping\EnviaShipment;
use App\Services\Order\StaffOrderNotifier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Manda a los colaboradores las instrucciones de un pedido con guía
 * generada (qué empacar, etiqueta y a qué sucursal llevarlo). Mismos
 * destinatarios que el aviso de pedido pagado: personal con permiso de
 * pedidos y ORDER_NOTIFY_EMAILS. Un correo por persona, en la cola, después
 * del commit. Nunca lanza: la guía ya está comprada.
 */
class ShipmentInstructionsNotifier
{
    public function send(EnviaShipment $shipment): void
    {
        if (! $shipment->isGenerated()) {
            return;
        }

        try {
            $recipients = StaffOrderNotifier::recipients();

            if ($recipients->isEmpty()) {
                Log::warning('envia.instructions.no_recipients', ['shipment_id' => $shipment->id]);
                $shipment->addEvent('No se enviaron instrucciones por correo: no hay destinatarios configurados.');
                $shipment->save();

                return;
            }

            foreach ($recipients as $email) {
                Mail::to($email)->queue((new StaffShipmentInstructions($shipment))->afterCommit());
            }

            $shipment->addEvent('Instrucciones enviadas por correo a '.$recipients->count().' '.($recipients->count() === 1 ? 'persona' : 'personas').'.');
            $shipment->save();
        } catch (Throwable $exception) {
            Log::error('envia.instructions.failed', ['shipment_id' => $shipment->id, 'error' => $exception::class]);
        }
    }
}
