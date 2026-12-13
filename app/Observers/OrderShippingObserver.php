<?php

namespace App\Observers;

use App\Jobs\PrepareEnviaShipment;
use App\Models\Shipping\EnviaSetting;
use App\Services\Shipping\Envia\ShipmentPreparer;
use Lunar\Models\Order;

/**
 * Etapa 5: cuando un pedido pasa a "pagado" (webhook de Mercado Pago,
 * reconciliación o cambio manual en el panel) pone en la cola la
 * preparación del envío. Se encola DESPUÉS del commit: si la transacción
 * del pago se revierte, no se prepara nada. No toca el flujo de pagos.
 */
class OrderShippingObserver
{
    public function saved(Order $order): void
    {
        if (! $order->wasChanged('status') && ! $order->wasRecentlyCreated) {
            return;
        }

        if (! in_array($order->status, ShipmentPreparer::PAID_STATUSES, true) || ! self::enabled()) {
            return;
        }

        PrepareEnviaShipment::dispatch($order->id)->afterCommit();
    }

    public static function enabled(): bool
    {
        return config('envia.auto_prepare') && EnviaSetting::current()->auto_prepare;
    }
}
