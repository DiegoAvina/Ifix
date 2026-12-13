<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\ShippingSetting;
use App\Services\Shipping\CartWeightCalculator;
use App\Services\Shipping\ProductWeightCatalog;
use Lunar\Models\Order;

/**
 * Peso de los productos de un pedido para cotizar con Envia: el peso
 * capturado en cada variante (Producto → Envío en el panel) por su
 * cantidad. Nunca se usa un dato dudoso sin advertirlo:
 *
 *  - missing:   sin peso → se suma el "peso por pieza" de Ajustes de envío.
 *  - invalid:   unidad vacía, desconocida o de longitud (p. ej. "mm") → el
 *               número NO se interpreta como kg; se suma el peso por pieza.
 *  - estimated: el peso es una estimación no verificada del catálogo
 *               (config/product_weights.php) → se suma, pero se advierte.
 */
class OrderPackageWeight
{
    public function __construct(private ProductWeightCatalog $catalog) {}

    /**
     * @return array{
     *     kg: float,
     *     default_kg: float,
     *     missing: array<int, array{name: string, quantity: int}>,
     *     invalid: array<int, array{name: string, quantity: int, sku: ?string, unit: string, reason: string}>,
     *     estimated: array<int, array{name: string, quantity: int, sku: ?string, status: string}>
     * }
     */
    public function forOrder(Order $order): array
    {
        // Solo líneas físicas: la de envío apunta a ShippingOption, que no es un modelo.
        $lines = $order->lines->where('type', 'physical')->values();
        $lines->loadMissing('purchasable');

        return $this->forItems($lines->map(fn ($line) => [
            'variant' => $line->purchasable,
            'quantity' => (int) $line->quantity,
            'name' => (string) ($line->description ?: 'Producto'),
        ])->all());
    }

    /**
     * Lo mismo para una lista de productos sin pedido (cotizaciones de prueba).
     *
     * @param  iterable<array{variant: mixed, quantity: int, name: string}>  $items
     */
    public function forItems(iterable $items): array
    {
        $default = (float) ShippingSetting::current()->default_item_weight_kg;

        $kg = 0.0;
        $volume = 0.0;
        // Lado más grande, mediano y chico entre todos los productos (cada uno ordenado de mayor a menor).
        $sides = [0.0, 0.0, 0.0];
        $missing = $invalid = $estimated = $noSize = [];

        foreach ($items as $item) {
            $quantity = (int) $item['quantity'];
            $name = (string) $item['name'];
            $variant = $item['variant'];
            $weight = CartWeightCalculator::variantWeight($variant);

            if ($weight['status'] === CartWeightCalculator::MISSING) {
                $missing[] = ['name' => $name, 'quantity' => $quantity];
            } elseif ($weight['status'] === CartWeightCalculator::INVALID_UNIT) {
                $invalid[] = ['name' => $name, 'quantity' => $quantity, 'sku' => $variant?->sku, 'unit' => $weight['unit'], 'reason' => $weight['reason']];
            } elseif ($status = $this->catalog->unverified($variant)) {
                $estimated[] = ['name' => $name, 'quantity' => $quantity, 'sku' => $variant?->sku, 'status' => $status];
            }

            $kg += ($weight['kg'] ?? $default) * $quantity;

            if ($cm = self::variantCm($variant)) {
                $volume += $cm[0] * $cm[1] * $cm[2] * $quantity;
                rsort($cm);
                $sides = [max($sides[0], $cm[0]), max($sides[1], $cm[1]), max($sides[2], $cm[2])];
            } else {
                $noSize[] = ['name' => $name, 'quantity' => $quantity];
            }
        }

        return [
            'kg' => round($kg, 3),
            'default_kg' => $default,
            'missing' => $missing,
            'invalid' => $invalid,
            'estimated' => $estimated,
            // Medidas: solo si TODOS los productos las tienen; si no, la caja se elige solo por peso.
            'size' => $noSize === [] && $volume > 0 ? ['volume_cm3' => round($volume, 1), 'sides_cm' => $sides] : null,
            'no_size' => $noSize,
        ];
    }

    private const LENGTH_TO_CM = ['mm' => 0.1, 'cm' => 1.0, 'm' => 100.0, 'in' => 2.54, 'ft' => 30.48];

    /**
     * [largo, ancho, alto] de la variante en cm; null si falta alguna medida
     * o su unidad no es de longitud.
     *
     * @return ?array{0: float, 1: float, 2: float}
     */
    public static function variantCm(mixed $variant): ?array
    {
        $cm = [];

        foreach (['length', 'width', 'height'] as $side) {
            $value = (float) ($variant?->{"{$side}_value"} ?? 0);
            $unit = strtolower(trim((string) ($variant?->{"{$side}_unit"} ?? '')));

            if ($value <= 0 || ! isset(self::LENGTH_TO_CM[$unit])) {
                return null;
            }

            $cm[] = $value * self::LENGTH_TO_CM[$unit];
        }

        return $cm;
    }

    /**
     * Advertencias en español (una por tipo de problema).
     *
     * @return array<int, string>
     */
    public function warnings(array $weight): array
    {
        $default = rtrim(rtrim(number_format($weight['default_kg'], 3, '.', ''), '0'), '.');
        $warnings = [];

        if ($weight['missing'] !== []) {
            $warnings[] = sprintf(
                'Sin peso capturado: %s. Se usó el peso por pieza de Ajustes de envío (%s kg). Captura su peso en Lunar (Producto → Envío) para una cotización exacta.',
                self::names($weight['missing']),
                $default,
            );
        }

        if (($weight['invalid'] ?? []) !== []) {
            $warnings[] = sprintf(
                'Unidad de peso inválida: %s. Solo se aceptan kg, g y lbs; se usó el peso por pieza de Ajustes de envío (%s kg). Corrige la unidad en Lunar (Producto → Envío).',
                self::invalidList($weight['invalid']),
                $default,
            );
        }

        if (($weight['estimated'] ?? []) !== []) {
            $warnings[] = sprintf(
                'Peso estimado, no verificado: %s. Pésalos y marca su peso como verificado (config/product_weights.php).',
                collect($weight['estimated'])
                    ->map(fn (array $item) => self::name($item).' ['.ProductWeightCatalog::label($item['status']).']')
                    ->implode(', '),
            );
        }

        return $warnings;
    }

    /**
     * Todas las advertencias en un texto, o null si no hay.
     */
    public function warning(array $weight): ?string
    {
        return implode(' ', $this->warnings($weight)) ?: null;
    }

    public static function names(array $items): string
    {
        return collect($items)->map(fn (array $item) => self::name($item))->implode(', ');
    }

    public static function invalidList(array $items): string
    {
        return collect($items)
            ->map(fn (array $item) => self::name($item).' ('.($item['sku'] ? $item['sku'].': ' : '').$item['reason'].')')
            ->implode(', ');
    }

    private static function name(array $item): string
    {
        return $item['quantity'] > 1 ? "{$item['name']} (×{$item['quantity']})" : $item['name'];
    }
}
