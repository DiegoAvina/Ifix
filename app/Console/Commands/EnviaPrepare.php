<?php

namespace App\Console\Commands;

use App\Jobs\PrepareEnviaShipment;
use App\Models\Shipping\EnviaPreparation;
use App\Observers\OrderShippingObserver;
use App\Services\Shipping\Envia\ShipmentPreparer;
use Illuminate\Console\Command;
use Lunar\Models\Order;

/**
 * Prepara envíos (etapa 5). No compra guías.
 *
 *  envia:preparar 12            prepara el pedido 12 ahora (repite si ya estaba).
 *  envia:preparar --pendientes  encola los pedidos pagados de los últimos
 *                               14 días que no tienen preparación (respaldo
 *                               por si un aviso se perdió; programado).
 */
class EnviaPrepare extends Command
{
    protected $signature = 'envia:preparar {pedido? : ID del pedido} {--pendientes : Encola los pagados sin preparar}';

    protected $description = 'Prepara el envío con Envia (caja, cotización y paquetería) sin comprar guías';

    public function handle(ShipmentPreparer $preparer): int
    {
        if ($id = $this->argument('pedido')) {
            $order = Order::query()->find($id);

            if (! $order) {
                $this->error("No existe el pedido {$id}.");

                return self::FAILURE;
            }

            $preparation = $preparer->prepare($order, force: true);
            $this->line("Pedido {$order->reference}: {$preparation->statusLabel()}");

            foreach ($preparation->review_reasons ?? [] as $reason) {
                $this->warn("  · {$reason}");
            }

            if ($option = $preparation->selected_option) {
                $this->info(sprintf('  Elegida: %s · %s · $%s', $option['carrierDescription'], $option['serviceDescription'], number_format($option['totalPrice'], 2)));
            }

            return self::SUCCESS;
        }

        if (! $this->option('pendientes')) {
            $this->error('Indica un pedido o --pendientes.');

            return self::FAILURE;
        }

        if (! OrderShippingObserver::enabled()) {
            $this->line('Preparación automática apagada.');

            return self::SUCCESS;
        }

        $ids = Order::query()
            ->whereIn('status', ShipmentPreparer::PAID_STATUSES)
            ->where('placed_at', '>=', now()->subDays(14))
            ->whereNotIn('id', EnviaPreparation::query()->select('order_id'))
            ->pluck('id');

        $ids->each(fn (int $id) => PrepareEnviaShipment::dispatch($id));
        $this->line("Pedidos en cola: {$ids->count()}");

        return self::SUCCESS;
    }
}
