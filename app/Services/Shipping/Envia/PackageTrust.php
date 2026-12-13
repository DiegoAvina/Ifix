<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\ShippingBox;

/**
 * Confianza de los datos de un paquete. Se calcula en un solo lugar y la
 * leen la preparación, el panel y la compra de guías:
 *
 *  - verificado: todos los productos tienen peso real (verificado en el
 *                catálogo o capturado en el panel) y la caja es real.
 *  - estimado:   algún peso/medida es estimado o por verificar, o la caja
 *                es SIMULADA. Solo sirve para cotizaciones de prueba.
 *  - incompleto: falta un peso, hay una unidad inválida o no hay caja.
 *
 * Solo "verificado" permite comprar una guía.
 */
final class PackageTrust
{
    public const VERIFIED = 'verificado';

    public const ESTIMATED = 'estimado';

    public const INCOMPLETE = 'incompleto';

    /**
     * @param  array{missing: array, invalid?: array, estimated?: array}  $products  resultado de OrderPackageWeight
     */
    public static function of(array $products, ?ShippingBox $box): string
    {
        return match (true) {
            $box === null, $products['missing'] !== [], ($products['invalid'] ?? []) !== [] => self::INCOMPLETE,
            ($products['estimated'] ?? []) !== [], (bool) $box->is_test => self::ESTIMATED,
            default => self::VERIFIED,
        };
    }

    public static function label(?string $trust): string
    {
        return match ($trust) {
            self::VERIFIED => 'Datos verificados',
            self::ESTIMATED => 'Datos estimados',
            self::INCOMPLETE => 'Datos incompletos',
            default => 'Sin dato',
        };
    }

    public static function color(?string $trust): string
    {
        return match ($trust) {
            self::VERIFIED => 'success',
            self::ESTIMATED => 'warning',
            self::INCOMPLETE => 'danger',
            default => 'gray',
        };
    }
}
