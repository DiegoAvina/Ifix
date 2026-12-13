<?php

namespace App\Console\Commands;

use App\Services\Shipping\ProductWeightCatalog;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Lunar\Models\ProductVariant;

/**
 * Carga en las variantes el peso y las medidas de config/product_weights.php
 * (por SKU). Solo toca peso (gramos, unidad "g") y, si la entrada trae
 * medidas, largo/ancho/alto (cm) y el volumen que deriva de ellas (litros,
 * igual que lo calcula la pestaña Envío de Lunar).
 *
 *   php artisan productos:pesos --simular     muestra qué cambiaría, sin tocar nada
 *   php artisan productos:pesos               aplica (pide confirmación)
 *
 * Nunca cambia el estado (verificado / estimado / por_verificar): ese solo
 * se edita a mano en el catálogo. Que un dato se cargue NO lo vuelve
 * verificado: la preparación de Envia deja esos pedidos en revisión.
 */
class ProductWeights extends Command
{
    use ConfirmableTrait;

    protected $signature = 'productos:pesos
        {--simular : Solo muestra los cambios, no modifica nada}
        {--sku=* : Limita a estos SKUs}
        {--force : No pide confirmación}';

    protected $description = 'Carga peso y medidas de producto por SKU (config/product_weights.php)';

    public function handle(ProductWeightCatalog $catalog): int
    {
        $entries = $catalog->entries();
        $only = array_filter((array) $this->option('sku'));

        if ($only !== []) {
            $entries = array_intersect_key($entries, array_flip($only));
        }

        if ($entries === []) {
            $this->warn('No hay datos en config/product_weights.php para esos SKUs.');

            return self::SUCCESS;
        }

        $variants = ProductVariant::query()->whereIn('sku', array_keys($entries))->get()->groupBy('sku');
        $rows = [];
        $changes = [];
        $notFound = [];

        foreach ($entries as $sku => $entry) {
            $matches = $variants->get($sku, collect());
            $status = ProductWeightCatalog::label($entry['status']);
            $newWeight = $this->number($entry['grams']).' g';
            $newSize = $entry['dimensions'] ? $this->size($entry['dimensions'], 'cm') : '(sin cambio)';

            if ($matches->isEmpty()) {
                $notFound[] = $sku;
                $rows[] = [$sku, '—', $newWeight, '—', $newSize, $status, 'NO ENCONTRADO'];

                continue;
            }

            foreach ($matches as $variant) {
                $target = $this->target($entry);
                $differs = collect($target)->filter(fn ($value, $column) => ! $this->same($variant->{$column}, $value))->keys()->all();

                $rows[] = [
                    $sku,
                    (float) $variant->weight_value > 0 ? $this->number($variant->weight_value).' '.($variant->weight_unit ?: '(vacía)') : '—',
                    $newWeight,
                    $this->size([$variant->length_value, $variant->width_value, $variant->height_value], (string) $variant->length_unit),
                    $newSize,
                    $status,
                    $differs === [] ? 'sin cambio' : 'actualizar',
                ];

                if ($differs !== []) {
                    $changes[$variant->id] = $target;
                }
            }
        }

        $this->table(['SKU', 'Peso actual', 'Peso nuevo', 'Medidas actuales', 'Medidas nuevas', 'Estado', 'Acción'], $rows);
        $this->line(sprintf('%d por actualizar · %d sin cambio · %d no encontrados', count($changes), count($rows) - count($changes) - count($notFound), count($notFound)));

        $unverified = collect($entries)->where('status', '!=', ProductWeightCatalog::VERIFIED)->count();
        if ($unverified > 0) {
            $this->warn("{$unverified} productos NO están verificados (estimado / por verificar): los pedidos con esos productos quedarán en revisión.");
        }

        if ($this->option('simular')) {
            $this->info('Simulación: no se modificó nada.');

            return self::SUCCESS;
        }

        if ($changes === []) {
            $this->info('No hay nada que actualizar.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed('Vas a cambiar pesos y medidas de producto en PRODUCCIÓN.')) {
            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('¿Aplicar '.count($changes).' cambios de peso y medidas?')) {
            $this->info('Cancelado: no se modificó nada.');

            return self::SUCCESS;
        }

        foreach ($changes as $id => $target) {
            // Sin eventos: solo peso, medidas y volumen, nada más del producto.
            ProductVariant::query()->whereKey($id)->update($target);
        }

        $this->info(count($changes).' variantes actualizadas.');

        return self::SUCCESS;
    }

    /**
     * Columnas que deja la entrada del catálogo.
     *
     * @return array<string, float|string>
     */
    private function target(array $entry): array
    {
        $target = ['weight_value' => $entry['grams'], 'weight_unit' => 'g'];

        if ($cm = $entry['dimensions']) {
            $target += [
                'length_value' => $cm[0], 'length_unit' => 'cm',
                'width_value' => $cm[1], 'width_unit' => 'cm',
                'height_value' => $cm[2], 'height_unit' => 'cm',
                'volume_value' => ProductWeightCatalog::liters($cm), 'volume_unit' => 'l',
            ];
        }

        return $target;
    }

    private function same(mixed $current, float|string $target): bool
    {
        return is_string($target)
            ? strtolower(trim((string) $current)) === $target
            : abs((float) $current - $target) < 0.00005;
    }

    private function size(array $values, string $unit): string
    {
        $values = array_map(fn ($v) => (float) $v, $values);

        return max($values) > 0 ? implode(' × ', array_map(fn ($v) => $this->number($v), $values)).' '.$unit : '—';
    }

    private function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.') ?: '0';
    }
}
