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
        $default = (float) ShippingSetting::current()->default_item_weight_kg;
        // Solo líneas físicas: la de envío apunta a ShippingOption, que no es un modelo.
        $lines = $order->lines->where('type', 'physical')->values();
        $lines->loadMissing('purchasable');

        $kg = 0.0;
        $missing = $invalid = $estimated = [];

        foreach ($lines as $line) {
            $quantity = (int) $line->quantity;
            $name = (string) ($line->description ?: 'Producto');
            $variant = $line->purchasable;
            $weight = CartWeightCalculator::variantWeight($variant);

            if ($weight['status'] === CartWeightCalculator::MISSING) {
                $missing[] = ['name' => $name, 'quantity' => $quantity];
            } elseif ($weight['status'] === CartWeightCalculator::INVALID_UNIT) {
                $invalid[] = ['name' => $name, 'quantity' => $quantity, 'sku' => $variant?->sku, 'unit' => $weight['unit'], 'reason' => $weight['reason']];
            } elseif ($status = $this->catalog->unverified($variant)) {
                $estimated[] = ['name' => $name, 'quantity' => $quantity, 'sku' => $variant?->sku, 'status' => $status];
            }

            $kg += ($weight['kg'] ?? $default) * $quantity;
        }

        return [
            'kg' => round($kg, 3),
            'default_kg' => $default,
            'missing' => $missing,
            'invalid' => $invalid,
            'estimated' => $estimated,
        ];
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
