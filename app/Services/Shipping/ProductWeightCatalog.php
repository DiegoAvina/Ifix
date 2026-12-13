<?php

namespace App\Services\Shipping;

/**
 * Pesos de producto por SKU de config/product_weights.php, con su estado
 * (verificado / estimado / por_verificar).
 *
 * unverified() dice si el peso que tiene HOY una variante es una de esas
 * estimaciones (mismo SKU y mismo peso). Si el personal captura otro peso
 * en el panel, ya no coincide y se toma como dato capturado.
 */
class ProductWeightCatalog
{
    public const VERIFIED = 'verificado';

    public const ESTIMATED = 'estimado';

    public const TO_VERIFY = 'por_verificar';

    public const STATUSES = [self::VERIFIED, self::ESTIMATED, self::TO_VERIFY];

    /**
     * @return array<string, array{grams: float, status: string, note: ?string}>
     */
    public function entries(): array
    {
        return collect(config('product_weights', []))
            ->filter(fn ($entry, $sku) => is_string($sku) && is_array($entry) && isset($entry['grams']))
            ->map(fn (array $entry) => [
                'grams' => (float) $entry['grams'],
                'status' => in_array($entry['status'] ?? null, self::STATUSES, true) ? $entry['status'] : self::TO_VERIFY,
                'note' => $entry['note'] ?? null,
            ])
            ->all();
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
