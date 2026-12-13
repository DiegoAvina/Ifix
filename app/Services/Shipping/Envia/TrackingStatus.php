<?php

namespace App\Services\Shipping\Envia;

/**
 * Catálogo oficial de estados de rastreo de Envia
 * (docs.envia.com/reference/track-shipments, "Catalog of statuses").
 *
 * El estado se guarda tal como llega. Solo "Delivered" cambia el pedido
 * (a "Entregado"); los de REVIEW se marcan para revisión y no tocan el
 * pedido, pagos ni reembolsos. Un estado fuera del catálogo también va a
 * revisión: no se adivina su significado.
 */
final class TrackingStatus
{
    public const DELIVERED = 'Delivered';

    /** Nombre oficial => etiqueta en español. */
    public const CATALOG = [
        'Created' => 'Guía creada',
        'Shipped' => 'En tránsito',
        'Delivered' => 'Entregado',
        'Canceled' => 'Cancelada',
        'Information' => 'Información',
        'N/A' => 'Sin información',
        'Pending' => 'Pendiente',
        'Picked Up' => 'Recolectado',
        'Out for Delivery' => 'En reparto',
        'Lost' => 'Extraviado',
        'Returned' => 'Devuelto',
        'Pickup at Office' => 'Para recoger en sucursal',
        'Delivered at Origin' => 'Devuelto al origen',
        'Damaged' => 'Dañado',
        'Redirected' => 'Redirigido',
        'Out for Pickup' => 'En ruta de recolección',
        '1 delivery attempt' => '1 intento de entrega',
        '2 delivery attempts' => '2 intentos de entrega',
        '3 delivery attempts' => '3 intentos de entrega',
        'Return problem' => 'Problema en la devolución',
        'Address error' => 'Error en la dirección',
        'Undeliverable' => 'No se puede entregar',
        'Delayed' => 'Retrasado',
        'Rejected' => 'Rechazado',
        '1 pickup attempt' => '1 intento de recolección',
        'Partially Shipped' => 'Enviado parcialmente',
        'Partially Delivered' => 'Entregado parcialmente',
        'Delivery Attempt' => 'Intento de entrega',
    ];

    /** Requieren que alguien lo revise (y quizá hable con el cliente). */
    public const REVIEW = [
        'Canceled', 'Lost', 'Returned', 'Pickup at Office', 'Delivered at Origin', 'Damaged',
        'Return problem', 'Address error', 'Undeliverable', 'Rejected', 'Partially Delivered',
    ];

    /** Avance aproximado: desempata avisos con la misma hora. */
    private const RANK = [
        'Created' => 1, 'Pending' => 1, 'Information' => 1, 'N/A' => 1,
        'Out for Pickup' => 2, '1 pickup attempt' => 2, 'Picked Up' => 3,
        'Shipped' => 4, 'Partially Shipped' => 4, 'Redirected' => 4, 'Delayed' => 4,
        'Out for Delivery' => 5, '1 delivery attempt' => 5, '2 delivery attempts' => 5,
        '3 delivery attempts' => 5, 'Delivery Attempt' => 5, 'Pickup at Office' => 5,
    ];

    /**
     * Nombre oficial (respeta mayúsculas del catálogo) o null si no existe.
     */
    public static function normalize(string $status): ?string
    {
        $status = trim($status);

        foreach (array_keys(self::CATALOG) as $official) {
            if (strcasecmp($official, $status) === 0) {
                return $official;
            }
        }

        return null;
    }

    public static function isKnown(string $status): bool
    {
        return self::normalize($status) !== null;
    }

    public static function isDelivered(?string $status): bool
    {
        return $status !== null && self::normalize($status) === self::DELIVERED;
    }

    /**
     * La paquetería ya tiene el paquete: "Picked Up" o cualquier estado
     * posterior en tránsito (por si el aviso de recolección se perdió).
     * Las alertas y "Delivered" se tratan aparte.
     */
    public static function confirmsPickup(?string $status): bool
    {
        if ($status === null || self::needsReview($status) || self::isDelivered($status)) {
            return false;
        }

        return self::rank($status) >= self::RANK['Picked Up'];
    }

    public static function needsReview(string $status): bool
    {
        $official = self::normalize($status);

        return $official === null || in_array($official, self::REVIEW, true);
    }

    public static function rank(?string $status): int
    {
        $official = $status === null ? null : self::normalize($status);

        return match (true) {
            $official === null => 0,
            $official === self::DELIVERED => 9,
            in_array($official, self::REVIEW, true) => 6,
            default => self::RANK[$official] ?? 0,
        };
    }

    public static function label(?string $status): string
    {
        if ($status === null || $status === '') {
            return 'Sin rastreo';
        }

        $official = self::normalize($status);

        return $official === null ? $status.' (no documentado)' : self::CATALOG[$official];
    }

    public static function color(?string $status): string
    {
        return match (true) {
            $status === null || $status === '' => 'gray',
            self::isDelivered($status) => 'success',
            self::needsReview($status) => 'danger',
            default => 'info',
        };
    }
}
