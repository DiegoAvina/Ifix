<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\ShippingBox;

/**
 * Elige la caja más chica (por volumen) que soporta el peso del pedido.
 * Solo considera cajas activas con "peso máximo" capturado: sin ese dato
 * no se puede saber si aguanta y no se supone. Un paquete por pedido.
 */
class BoxSelector
{
    /**
     * @return array{box: ?ShippingBox, reason: ?string, considered: array<int, array{box: string, fits: bool, why: ?string}>}
     */
    public function select(float $productsKg): array
    {
        $boxes = ShippingBox::query()->active()->get();

        if ($boxes->isEmpty()) {
            return ['box' => null, 'reason' => 'No hay cajas activas en Tienda en línea → Cajas de envío.', 'considered' => []];
        }

        $considered = [];
        $candidates = [];

        foreach ($boxes as $box) {
            $total = $productsKg + $box->weight_kg;
            $why = match (true) {
                ! $box->max_weight_kg => 'sin peso máximo capturado',
                $total > $box->max_weight_kg => sprintf('soporta %s kg y el paquete pesa %s kg', $this->kg($box->max_weight_kg), $this->kg($total)),
                default => null,
            };

            $considered[] = ['box' => $box->label(), 'fits' => $why === null, 'why' => $why];

            if ($why === null) {
                $candidates[] = $box;
            }
        }

        if ($candidates === []) {
            return [
                'box' => null,
                'reason' => 'Ninguna caja soporta el peso del pedido ('.$this->kg($productsKg).' kg de productos) o no tienen peso máximo capturado.',
                'considered' => $considered,
            ];
        }

        $box = collect($candidates)
            ->sortBy(fn (ShippingBox $box) => [$box->length_cm * $box->width_cm * $box->height_cm, $box->max_weight_kg, $box->position])
            ->first();

        return ['box' => $box, 'reason' => null, 'considered' => $considered];
    }

    private function kg(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') ?: '0';
    }
}
