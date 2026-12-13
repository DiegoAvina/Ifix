<?php

namespace App\Services\Shipping;

use App\Models\Shipping\VariantShippingVerification;

/**
 * Pesos de producto por SKU de config/product_weights.php, con su estado
 * (verificado / estimado / por_verificar).
 *
 * unverified() dice si el peso que tiene HOY una variante es una de esas
 * estimaciones (mismo SKU y mismo peso). Deja de serlo si el personal
 * captura otro peso en el panel, o si marca "Peso y medidas verificados"
 * en Producto → Envío (VariantShippingVerification, mientras no cambien).
 */
class ProductWeightCatalog
{
    public const VERIFIED = 'verificado';

    public const ESTIMATED = 'estimado';

    public const TO_VERIFY = 'por_verificar';

    public const STATUSES = [self::VERIFIED, self::ESTIMATED, self::TO_VERIFY];

    /**
     * @return array<string, array{grams: float, dimensions: ?array{0: float, 1: float, 2: float}, status: string, note: ?string}>
     */
    public function entries(): array
    {
        return collect(config('product_weights', []))
            ->filter(fn ($entry, $sku) => is_string($sku) && is_array($entry) && isset($entry['grams']))
            ->map(fn (array $entry) => [
                'grams' => (float) $entry['grams'],
                'dimensions' => self::dimensions($entry['dimensions'] ?? null),
                'status' => in_array($entry['status'] ?? null, self::STATUSES, true) ? $entry['status'] : self::TO_VERIFY,
                'note' => $entry['note'] ?? null,
            ])
            ->all();
    }

    /**
     * [largo, ancho, alto] en cm, todos mayores a 0; si no, null (no se usan).
     *
     * @return ?array{0: float, 1: float, 2: float}
     */
    public static function dimensions(mixed $value): ?array
    {
        if (! is_array($value) || count($value) !== 3) {
            return null;
        }

        $cm = array_map(fn ($v) => is_numeric($v) ? (float) $v : 0.0, array_values($value));

        return min($cm) > 0 ? $cm : null;
    }

    /**
     * Volumen en litros de unas medidas en cm (como lo guarda Lunar).
     */
    public static function liters(array $cm): float
    {
        return round($cm[0] * $cm[1] * $cm[2] / 1000, 4);
    }

    /**
     * Estado de la estimación si la variante tiene exactamente el peso
     * NO verificado del catálogo; null si su peso no es una estimación.
     */
    public function unverified(mixed $variant): ?string
    {
        $sku = (string) ($variant?->sku ?? '');
        $entry = $sku === '' ? null : ($this->entries()[$sku] ?? null);

        if (! $entry || $entry['status'] === self::VERIFIED) {
            return null;
        }

        // Verificado en el panel (Producto → Envío) con los mismos datos de hoy.
        if (VariantShippingVerification::currentFor($variant)) {
            return null;
        }

        $kg = CartWeightCalculator::variantKg($variant);

        return $kg !== null && abs($kg - $entry['grams'] / 1000) < 0.0005 ? $entry['status'] : null;
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::VERIFIED => 'verificado',
            self::ESTIMATED => 'estimado',
            default => 'por verificar',
        };
    }
}
