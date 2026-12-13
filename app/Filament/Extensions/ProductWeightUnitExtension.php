<?php

namespace App\Filament\Extensions;

use App\Filament\Support\StaffAccess;
use App\Models\Shipping\VariantShippingVerification;
use App\Services\Shipping\CartWeightCalculator;
use App\Services\Shipping\ProductWeightCatalog;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Support\Extending\EditPageExtension;
use Lunar\Models\Product;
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
 *
 * También permite marcar el peso y las medidas como verificados
 * físicamente (VariantShippingVerification): botón en el encabezado y el
 * estado debajo del título. Cambiar peso, medidas o unidades anula la marca.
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

    // ── Peso y medidas verificados ──────────────────────────────────────

    public function headerActions(array $actions): array
    {
        return [
            ...$actions,
            Action::make('verify_shipping')
                ->label('Marcar peso y medidas como verificados')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn () => self::canManage() && ($v = $this->variant()) && ! VariantShippingVerification::currentFor($v))
                ->disabled(fn () => ! VariantShippingVerification::canVerify($this->variant()))
                ->tooltip(fn () => VariantShippingVerification::canVerify($this->variant()) ? null : 'Primero captura y guarda el peso con su unidad (kg, g o lbs).')
                ->requiresConfirmation()
                ->modalHeading('¿Pesaste y mediste este producto?')
                ->modalDescription(fn () => 'Se marcan como verificados los datos GUARDADOS: '.self::describe($this->variant()).'. Si cambiaste algo en el formulario, guárdalo primero. Solo los datos verificados permiten preparar envíos y comprar guías.')
                ->modalSubmitActionLabel('Sí, los pesé y medí')
                ->action(function () {
                    $variant = $this->variant();

                    if (! self::canManage() || ! $variant || ! VariantShippingVerification::canVerify($variant)) {
                        Notification::make()->title('No se pudo verificar: falta el peso o su unidad.')->danger()->send();

                        return;
                    }

                    VariantShippingVerification::verify($variant, Filament::auth()->user());
                    Notification::make()->title('Peso y medidas marcados como verificados')->body(self::describe($variant))->success()->send();
                }),
            Action::make('unverify_shipping')
                ->label('Quitar verificación')
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->visible(fn () => self::canManage() && ($v = $this->variant()) && VariantShippingVerification::currentFor($v))
                ->requiresConfirmation()
                ->modalDescription('El producto volverá a contar como no verificado si su peso viene del catálogo de estimaciones.')
                ->action(function () {
                    if (self::canManage() && ($variant = $this->variant())) {
                        VariantShippingVerification::unverify($variant);
                        Notification::make()->title('Verificación quitada')->success()->send();
                    }
                }),
        ];
    }

    public function subheading($title, ?Model $record): ?string
    {
        $variant = $this->variant();

        if (! $variant) {
            return $title;
        }

        $status = match (true) {
            (bool) ($v = VariantShippingVerification::currentFor($variant)) => '✓ Peso y medidas verificados'
                .($v->staff_name ? ' por '.$v->staff_name : '')
                .' el '.$v->verified_at->timezone('America/Mexico_City')->format('d/m/Y H:i').'.',
            (bool) app(ProductWeightCatalog::class)->unverified($variant) => '⚠ Peso y medidas ESTIMADOS (no verificados). Pésalo y mídelo, guarda los datos reales y márcalos como verificados.',
            VariantShippingVerification::query()->where('product_variant_id', $variant->id)->exists() => 'La verificación anterior ya no cuenta: cambiaron el peso o las medidas. Revísalos y vuelve a marcarlos.',
            default => null,
        };

        return trim(implode(' ', array_filter([$title, $status]))) ?: null;
    }

    /**
     * Variante de la página: la de "Variante → Envío" o la única del producto.
     */
    private function variant(): ?ProductVariant
    {
        $record = $this->caller?->getRecord();

        $variant = match (true) {
            $record instanceof ProductVariant => $record,
            $record instanceof Product => $record->variants()->withTrashed()->first(),
            default => null,
        };

        return $variant?->fresh();
    }

    private static function canManage(): bool
    {
        return StaffAccess::any('catalog:manage-products');
    }

    private static function describe(?ProductVariant $variant): string
    {
        if (! $variant) {
            return '';
        }

        $number = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
        $weight = $number($variant->weight_value).' '.$variant->weight_unit;
        $cm = collect(['length', 'width', 'height'])->map(fn ($side) => $number($variant->{"{$side}_value"}))->all();

        return "peso {$weight}"
            .(array_filter($cm, fn ($v) => (float) $v > 0) === [] ? ', sin medidas' : ', medidas '.implode(' × ', $cm).' '.$variant->length_unit);
    }
}
