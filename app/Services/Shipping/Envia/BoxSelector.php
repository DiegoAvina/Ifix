<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\ShippingBox;

/**
 * Elige la caja más chica (por volumen) que soporta el paquete. Un paquete
 * por pedido.
 *
 *  - Peso: solo cajas activas con "peso máximo" capturado; sin ese dato no
 *    se puede saber si aguanta y no se supone.
 *  - Medidas (si todos los productos las tienen): cada producto debe caber
 *    acostado o parado (sus lados, de mayor a menor, contra los de la caja),
 *    y el volumen de los productos no debe pasar el FILL de la caja (deja
 *    espacio para relleno). Se usan medidas exteriores de la caja.
 *  - Cajas SIMULADAS: la operación real nunca las considera; solo el modo
 *    de prueba ($allowSimulated).
 */
class BoxSelector
{
    /**
     * Fracción del volumen de la caja que pueden ocupar los productos.
     */
    public const FILL = 0.8;

    /**
     * @param  ?array{volume_cm3: float, sides_cm: array{0: float, 1: float, 2: float}}  $size  medidas de los productos (OrderPackageWeight)
     * @return array{box: ?ShippingBox, reason: ?string, considered: array<int, array{box: string, fits: bool, why: ?string, simulated: bool}>}
     */
    public function select(float $productsKg, bool $allowSimulated = false, ?array $size = null): array
    {
        $boxes = ShippingBox::query()->active()
            ->when(! $allowSimulated, fn ($query) => $query->real())
            ->get();

        if ($boxes->isEmpty()) {
            return [
                'box' => null,
                'reason' => $allowSimulated
                    ? 'No hay cajas activas (reales ni simuladas) en Tienda en línea → Cajas de envío.'
                    : 'No hay cajas reales activas en Tienda en línea → Cajas de envío (las simuladas no se usan en pedidos reales).',
                'considered' => [],
            ];
        }

        $considered = [];
        $candidates = [];

        foreach ($boxes as $box) {
            $total = $productsKg + $box->weight_kg;
            $volume = $box->length_cm * $box->width_cm * $box->height_cm;
            $boxSides = [$box->length_cm, $box->width_cm, $box->height_cm];
            rsort($boxSides);
            $tooBig = $size !== null && collect($size['sides_cm'])->contains(fn (float $side, int $i) => $side > $boxSides[$i]);

            $why = match (true) {
                ! $box->max_weight_kg => 'sin peso máximo capturado',
                $total > $box->max_weight_kg => sprintf('soporta %s kg y el paquete pesa %s kg', $this->kg($box->max_weight_kg), $this->kg($total)),
                $tooBig => sprintf('un producto (%s cm) no cabe en %s cm', implode(' × ', array_map(fn ($v) => $this->kg($v), $size['sides_cm'])), implode(' × ', array_map(fn ($v) => $this->kg($v), $boxSides))),
                $size !== null && $size['volume_cm3'] > $volume * self::FILL => sprintf('los productos ocupan %s cm³ y caben %s cm³ (%d %% de la caja)', $this->kg($size['volume_cm3']), $this->kg(round($volume * self::FILL)), self::FILL * 100),
                default => null,
            };

            $considered[] = ['box' => $box->label(), 'fits' => $why === null, 'why' => $why, 'simulated' => (bool) $box->is_test];

            if ($why === null) {
                $candidates[] = $box;
            }
        }

        if ($candidates === []) {
            return [
                'box' => null,
                'reason' => 'Ninguna caja soporta el paquete ('.$this->kg($productsKg).' kg de productos'.($size ? ', '.$this->kg($size['volume_cm3']).' cm³' : '').') o no tienen peso máximo capturado.',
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
