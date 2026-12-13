<?php

namespace App\Filament\Extensions;

use App\Services\Shipping\CartWeightCalculator;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Support\Extending\EditPageExtension;
use Lunar\Models\ProductVariant;

/**
 * Pestaña "Envío" de Lunar (producto con una variante y página de variante).
 *
 * El selector de unidad solo ofrece kg, g y lbs, pero Filament no valida
 * que el valor esté entre las opciones: una variante guardada con "mm" (el
 * antiguo valor por omisión) se podía volver a guardar con peso y "mm",
 * y la unidad se veía en blanco. Aquí se rechaza el guardado si hay peso y
 * la unidad no es de masa. No se cambia la unidad por el personal: tiene
 * que elegirla.
 *
 * Sin peso (0) se puede guardar con cualquier unidad: la variante cuenta
 * como "sin peso" y nada la lee como kg.
 */
class ProductWeightUnitExtension extends EditPageExtension
{
    public function beforeSave(array $data): array
    {
        // ManageProductShipping guarda en $dimensions; ManageVariantShipping en $data.
        [$values, $errorKey] = array_key_exists('dimensions', $data)
            ? [(array) $data['dimensions'], 'dimensions.weight_value']
            : [$data, 'data.weight_value'];

        if (! array_key_exists('weight_value', $values)) {
            return $data;
        }

        $weight = CartWeightCalculator::variantWeight(new ProductVariant([
            'weight_value' => $values['weight_value'],
            'weight_unit' => $values['weight_unit'] ?? null,
        ]));

        if ($weight['status'] === CartWeightCalculator::INVALID_UNIT) {
            throw ValidationException::withMessages([
                $errorKey => self::message($weight['unit']),
            ]);
        }

        return $data;
    }

    public static function message(string $unit): string
    {
        return $unit === ''
            ? 'Elige la unidad de peso (kg, g o lbs) antes de guardar.'
            : "La unidad de peso guardada es '{$unit}', que no es de masa. Elige kg, g o lbs en la lista antes de guardar.";
    }
}
