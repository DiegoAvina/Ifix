<?php

namespace App\Console\Commands;

use App\Services\Shipping\CartWeightCalculator;
use App\Services\Shipping\ProductWeightCatalog;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Lunar\Models\ProductVariant;

/**
 * Carga en las variantes los pesos de config/product_weights.php (por SKU,
 * en gramos). Solo toca weight_value y weight_unit.
 *
 *   php artisan productos:pesos --simular     muestra qué cambiaría, sin tocar nada
 *   php artisan productos:pesos               aplica (pide confirmación)
 *
 * Que un peso se cargue NO lo vuelve verificado: mientras su estado en el
 * catálogo sea "estimado" o "por_verificar", la preparación de Envia deja
 * esos pedidos en revisión.
 */
class ProductWeights extends Command
{
    use ConfirmableTrait;

    protected $signature = 'productos:pesos
        {--simular : Solo muestra los cambios, no modifica nada}
        {--sku=* : Limita a estos SKUs}
        {--force : No pide confirmación}';

    protected $description = 'Carga los pesos de producto por SKU (config/product_weights.php)';

    public function handle(ProductWeightCatalog $catalog): int
    {
        $entries = $catalog->entries();
        $only = array_filter((array) $this->option('sku'));

        if ($only !== []) {
            $entries = array_intersect_key($entries, array_flip($only));
        }

        if ($entries === []) {
            $this->warn('No hay pesos en config/product_weights.php para esos SKUs.');

            return self::SUCCESS;
        }

        $variants = ProductVariant::query()->with('product')->whereIn('sku', array_keys($entries))->get()->groupBy('sku');
        $rows = [];
        $changes = [];
        $notFound = [];

        foreach ($entries as $sku => $entry) {
            $matches = $variants->get($sku, collect());

            if ($matches->isEmpty()) {
                $notFound[] = $sku;
                $rows[] = [$sku, '—', '—', $this->grams($entry['grams']), ProductWeightCatalog::label($entry['status']), 'NO ENCONTRADO'];

                continue;
            }

            foreach ($matches as $variant) {
                $same = (float) $variant->weight_value === $entry['grams'] && strtolower((string) $variant->weight_unit) === 'g';
                $current = (float) $variant->weight_value > 0 || $variant->weight_unit
                    ? rtrim(rtrim(number_format((float) $variant->weight_value, 3, '.', ''), '0'), '.').' '.($variant->weight_unit ?: '(vacía)')
                    : '—';
                $note = CartWeightCalculator::variantWeight($variant)['reason'];

                $rows[] = [
                    $sku,
                    mb_strimwidth((string) $variant->product?->translateAttribute('name'), 0, 40, '…'),
                    $current.($note && (float) $variant->weight_value > 0 ? " ({$note})" : ''),
                    $this->grams($entry['grams']),
                    ProductWeightCatalog::label($entry['status']),
                    $same ? 'sin cambio' : 'actualizar',
                ];

                if (! $same) {
                    $changes[$variant->id] = $entry['grams'];
                }
            }
        }

        $this->table(['SKU', 'Producto', 'Actual', 'Nuevo', 'Estado', 'Acción'], $rows);
        $this->line(sprintf('%d por actualizar · %d sin cambio · %d no encontrados', count($changes), count($rows) - count($changes) - count($notFound), count($notFound)));

        $unverified = collect($entries)->where('status', '!=', ProductWeightCatalog::VERIFIED)->count();
        if ($unverified > 0) {
            $this->warn("{$unverified} pesos NO están verificados (estimado / por verificar): los pedidos con esos productos quedarán en revisión.");
        }

        if ($this->option('simular')) {
            $this->info('Simulación: no se modificó nada.');

            return self::SUCCESS;
        }

        if ($changes === []) {
            $this->info('No hay nada que actualizar.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed('Vas a cambiar pesos de producto en PRODUCCIÓN.')) {
            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('¿Aplicar '.count($changes).' cambios de peso?')) {
            $this->info('Cancelado: no se modificó nada.');

            return self::SUCCESS;
        }

        foreach ($changes as $id => $grams) {
            // Sin eventos: solo peso y unidad, nada más del producto.
            ProductVariant::query()->whereKey($id)->update(['weight_value' => $grams, 'weight_unit' => 'g']);
        }

        $this->info(count($changes).' variantes actualizadas.');

        return self::SUCCESS;
    }

    private function grams(float $grams): string
    {
        return rtrim(rtrim(number_format($grams, 3, '.', ''), '0'), '.').' g';
    }
}
