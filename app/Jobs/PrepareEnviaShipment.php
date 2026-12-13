<?php

namespace App\Jobs;

use App\Services\Shipping\Envia\ShipmentPreparer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Lunar\Models\Order;

/**
 * Prepara el envío de un pedido pagado (etapa 5) en la cola actual.
 * Único por pedido mientras está en la cola; ShipmentPreparer además
 * bloquea la fila del pedido, así que no se cotiza dos veces.
 * Solo reintenta fallos técnicos de Envia (no compra guías).
 */
class PrepareEnviaShipment implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public int $uniqueFor = 900;

    public function __construct(public int $orderId) {}

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function handle(ShipmentPreparer $preparer): void
    {
        $order = Order::query()->find($this->orderId);

        if ($order) {
            $preparer->prepare($order);
        }
    }
}
