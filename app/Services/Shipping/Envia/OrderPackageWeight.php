<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\ShippingSetting;
use App\Services\Shipping\CartWeightCalculator;
use Lunar\Models\Order;

/**
 * Peso de los productos de un pedido para cotizar con Envia: el peso
 * capturado en cada variante (Producto → Envío en el panel) por su
 * cantidad. A los productos sin peso se les pone el "peso por pieza" de
 * Ajustes de envío y se avisa cuáles son: nunca se usa sin advertirlo.
 */
class OrderPackageWeight
{
    /**
     * @return array{kg: float, default_kg: float, missing: array<int, array{name: string, quantity: int}>}
     */
    public function forOrder(Order $order): array
    {
        $default = (float) ShippingSetting::current()->default_item_weight_kg;
        // Solo líneas físicas: la de envío apunta a ShippingOption, que no es un modelo.
        $lines = $order->lines->where('type', 'physical')->values();
        $lines->loadMissing('purchasable');

        $kg = 0.0;
        $missing = [];

        foreach ($lines as $line) {
            $quantity = (int) $line->quantity;
            $variantKg = CartWeightCalculator::variantKg($line->purchasable);

            if ($variantKg === null) {
                $missing[] = ['name' => (string) ($line->description ?: 'Producto'), 'quantity' => $quantity];
                $variantKg = $default;
            }

            $kg += $variantKg * $quantity;
        }

        return [
            'kg' => round($kg, 3),
            'default_kg' => $default,
            'missing' => $missing,
        ];
    }

    /**
     * Advertencia en español si hubo productos sin peso, o null.
     */
    public function warning(array $weight): ?string
    {
        if ($weight['missing'] === []) {
            return null;
        }

        $names = collect($weight['missing'])
            ->map(fn (array $item) => $item['quantity'] > 1 ? "{$item['name']} (×{$item['quantity']})" : $item['name'])
            ->implode(', ');

        return sprintf(
            'Sin peso capturado: %s. Se usó el peso por pieza de Ajustes de envío (%s kg). Captura su peso en Lunar (Producto → Envío) para una cotización exacta.',
            $names,
            rtrim(rtrim(number_format($weight['default_kg'], 3, '.', ''), '0'), '.'),
        );
    }
}
