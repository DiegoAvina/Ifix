<?php

namespace App\Mail\Orders;

use App\Models\Shipping\EnviaShipment;

/**
 * "Tu pedido va en camino". Lo manda el rastreo de Envia cuando la
 * paquetería recoge el paquete (etapa 8) o el panel al cambiar el estado.
 * Si el pedido tiene guía generada, incluye paquetería, número de guía y
 * el enlace de rastreo de Envia.
 */
class OrderDispatched extends OrderStatusMail
{
    protected function subjectLine(string $reference): string
    {
        return "Tu pedido {$reference} va en camino";
    }

    protected function viewName(): string
    {
        return 'emails.orders.dispatched';
    }

    protected function viewData(): array
    {
        return ['tracking' => EnviaShipment::customerTracking($this->order->id)];
    }
}
