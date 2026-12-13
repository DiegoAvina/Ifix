<?php

namespace App\Services\Shipping;

use App\Models\Shipping\ShippingSetting;
use Illuminate\Support\Facades\Log;
use Lunar\Models\Contracts\Cart;

/**
 * Peso total del carrito en kg: el peso capturado de cada variante (pestaña
 * Envío del producto en el panel) por su cantidad. Si una variante no tiene
 * peso, o su unidad no es de masa, se usa el peso por pieza de "Ajustes de
 * envío" (hoy 1 kg), igual que con un producto sin peso.
 *
 * Unidades: solo las de masa que Lunar permite capturar (config
 * lunar.shipping.measurements.weight): kg, g y lbs. Lunar crea la columna
 * weight_unit con "mm" por omisión (su macro dimensions()), así que una
 * unidad vacía, desconocida o de longitud NUNCA se interpreta como kg.
 */
class CartWeightCalculator
{
    /**
     * Factor a kg de cada unidad de masa aceptada (las mismas de Lunar).
     */
    public const UNITS_TO_KG = ['kg' => 1.0, 'g' => 0.001, 'lbs' => 0.453592];

    /**
     * Unidades de longitud: si aparecen en weight_unit es un error de captura.
     */
    private const LENGTH_UNITS = ['mm', 'cm', 'm', 'km', 'in', 'ft', 'yd'];

    public const VALID = 'valid';

    public const MISSING = 'missing';

    public const INVALID_UNIT = 'invalid_unit';

    /**
     * Variantes ya avisadas en el log durante esta petición (sin repetir).
     *
     * @var array<int|string, true>
     */
    private static array $logged = [];

    public function forCart(Cart $cart): float
    {
        $default = (float) ShippingSetting::current()->default_item_weight_kg;

        return (float) $cart->lines->sum(function ($line) use ($default) {
            $weight = self::variantWeight($line->purchasable);

            if ($weight['status'] === self::INVALID_UNIT) {
                self::logInvalid($line->purchasable, $weight);
            }

            return ($weight['kg'] ?? $default) * (int) $line->quantity;
        });
    }

    /**
     * Peso válido de una variante en kg; null si falta o si la unidad no es
     * de masa. Lo usan el carrito (tarifas del checkout) y Envia.
     */
    public static function variantKg(mixed $variant): ?float
    {
        return self::variantWeight($variant)['kg'];
    }

    /**
     * Diagnóstico del peso capturado de una variante.
     *
     * @return array{status: string, kg: ?float, unit: string, reason: ?string}
     */
    public static function variantWeight(mixed $variant): array
    {
        $value = (float) ($variant?->weight_value ?? 0);
        $unit = strtolower(trim((string) ($variant?->weight_unit ?? '')));

        if ($value <= 0) {
            return ['status' => self::MISSING, 'kg' => null, 'unit' => $unit, 'reason' => 'sin peso capturado'];
        }

        if (isset(self::UNITS_TO_KG[$unit])) {
            return ['status' => self::VALID, 'kg' => $value * self::UNITS_TO_KG[$unit], 'unit' => $unit, 'reason' => null];
        }

        $reason = match (true) {
            $unit === '' => 'unidad de peso vacía',
            in_array($unit, self::LENGTH_UNITS, true) => "unidad '{$unit}' es de longitud, no de masa",
            default => "unidad de peso '{$unit}' desconocida",
        };

        return ['status' => self::INVALID_UNIT, 'kg' => null, 'unit' => $unit, 'reason' => $reason];
    }

    private static function logInvalid(mixed $variant, array $weight): void
    {
        $key = $variant?->getKey() ?? spl_object_id($variant);

        if (isset(self::$logged[$key])) {
            return;
        }

        self::$logged[$key] = true;

        Log::warning('shipping.weight.invalid_unit', [
            'variant_id' => $variant?->getKey(),
            'sku' => $variant?->sku,
            'unit' => $weight['unit'],
            'reason' => $weight['reason'],
        ]);
    }
}
