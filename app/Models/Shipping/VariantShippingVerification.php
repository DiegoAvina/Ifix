<?php

namespace App\Models\Shipping;

use App\Services\Shipping\CartWeightCalculator;
use Illuminate\Database\Eloquent\Model;
use Lunar\Admin\Models\Staff;

/**
 * Peso y medidas de una variante verificados físicamente desde el panel.
 * Solo cuenta mientras la variante tenga los mismos datos que se
 * verificaron (signature): cambiar peso, medidas o unidades la anula.
 */
class VariantShippingVerification extends Model
{
    protected $fillable = ['product_variant_id', 'signature', 'staff_id', 'staff_name', 'verified_at'];

    protected $casts = ['verified_at' => 'datetime'];

    /**
     * Firma de los datos de envío actuales de la variante.
     */
    public static function signatureOf(mixed $variant): string
    {
        $part = fn (string $field) => rtrim(rtrim(number_format((float) ($variant?->{"{$field}_value"} ?? 0), 4, '.', ''), '0'), '.')
            .strtolower(trim((string) ($variant?->{"{$field}_unit"} ?? '')));

        return implode('|', array_map($part, ['weight', 'length', 'width', 'height']));
    }

    /**
     * La verificación vigente de la variante (firma igual a sus datos de hoy), o null.
     */
    public static function currentFor(mixed $variant): ?self
    {
        $id = $variant?->id;

        if (! $id) {
            return null;
        }

        $record = static::query()->where('product_variant_id', $id)->first();

        return $record && hash_equals($record->signature, self::signatureOf($variant)) ? $record : null;
    }

    /**
     * Solo se puede verificar con un peso válido (no vacío ni con unidad inválida).
     */
    public static function canVerify(mixed $variant): bool
    {
        return CartWeightCalculator::variantWeight($variant)['status'] === CartWeightCalculator::VALID;
    }

    public static function verify(mixed $variant, ?Staff $staff): self
    {
        return static::query()->updateOrCreate(
            ['product_variant_id' => $variant->id],
            [
                'signature' => self::signatureOf($variant),
                'staff_id' => $staff?->id,
                'staff_name' => $staff ? trim($staff->first_name.' '.$staff->last_name) : null,
                'verified_at' => now(),
            ],
        );
    }

    public static function unverify(mixed $variant): void
    {
        static::query()->where('product_variant_id', $variant->id)->delete();
    }
}
