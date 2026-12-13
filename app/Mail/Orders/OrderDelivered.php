<?php

namespace App\Mail\Orders;

/**
 * "Tu pedido fue entregado". Lo manda el rastreo de Envia cuando la
 * paquetería reporta la entrega (etapa 8) o el panel al cambiar el estado.
 */
class OrderDelivered extends OrderStatusMail
{
    protected function subjectLine(string $reference): string
    {
        return "Tu pedido {$reference} fue entregado";
    }

    protected function viewName(): string
    {
        return 'emails.orders.delivered';
    }
}
