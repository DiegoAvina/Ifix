<?php

namespace App\Services\Shipping\Envia;

/**
 * Modalidad de un servicio cotizado: dónde se entrega el paquete a la
 * paquetería (origen) y dónde lo recibe el cliente (destino).
 *
 * Envia lo da como código en "dropOffType" (dropOff numérico) y como texto
 * en "dropOff" (dropOffDescription): "Puerta a puerta",
 * "Sucursal a puerta", "Puerta a sucursal" (o en inglés "Door - Branch").
 * Si no viene, en el nombre del servicio ("Ocurre - domicilio",
 * "Domicilio - ocurre"). La primera parte es el ORIGEN; la última, el DESTINO.
 *
 * Sin descripción reconocible no se adivina: origen y destino quedan null.
 * (Sandbox 13/12/2026: "Sucursal a puerta" exige sucursal de origen, error 1127.)
 */
final class ServiceModality
{
    public const DOOR = 'door';

    public const BRANCH = 'branch';

    /**
     * dropOff numérico (sandbox 13/12/2026: 0 "Puerta a puerta", 1 "Sucursal
     * a puerta", 2 "Puerta a sucursal"; 3 = ambas según
     * docs.envia.com/reference/carrier-branches).
     */
    private const TYPES = [
        0 => ['origin' => self::DOOR, 'destination' => self::DOOR],
        1 => ['origin' => self::BRANCH, 'destination' => self::DOOR],
        2 => ['origin' => self::DOOR, 'destination' => self::BRANCH],
        3 => ['origin' => self::BRANCH, 'destination' => self::BRANCH],
    ];

    private const BRANCH_WORDS = '/\b(sucursal|branch|ocurre|office|oficina)\b/u';

    private const DOOR_WORDS = '/\b(puerta|door|domicilio|home|address)\b/u';

    /**
     * @return array{origin: ?string, destination: ?string}
     */
    public static function of(array $option): array
    {
        // Código numérico de Envia (dropOff en la cotización): el dato más fiable.
        $type = $option['dropOffType'] ?? null;

        if (is_int($type) && isset(self::TYPES[$type])) {
            return self::TYPES[$type];
        }

        foreach ([$option['dropOff'] ?? null, $option['serviceDescription'] ?? null] as $text) {
            $parts = self::parts($text);

            if ($parts === null) {
                continue;
            }

            $origin = self::kind($parts[0]);
            $destination = self::kind($parts[1]);

            if ($origin !== null || $destination !== null) {
                return ['origin' => $origin, 'destination' => $destination];
            }
        }

        return ['origin' => null, 'destination' => null];
    }

    /**
     * Hay que llevar el paquete a una sucursal de la paquetería.
     */
    public static function picksUpAtBranch(array $option): bool
    {
        return self::of($option)['origin'] === self::BRANCH;
    }

    /**
     * El cliente recoge el paquete en una sucursal ("ocurre").
     */
    public static function deliversToBranch(array $option): bool
    {
        return self::of($option)['destination'] === self::BRANCH;
    }

    /**
     * "Sucursal a puerta" → ["sucursal", "puerta"]; null si no son dos partes.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function parts(mixed $text): ?array
    {
        if (! is_string($text) || trim($text) === '') {
            return null;
        }

        $parts = preg_split('/\s+(?:a|-|–|→|to)\s+/u', mb_strtolower(trim($text)));

        return count($parts) === 2 ? [$parts[0], $parts[1]] : null;
    }

    private static function kind(string $part): ?string
    {
        return match (true) {
            (bool) preg_match(self::BRANCH_WORDS, $part) => self::BRANCH,
            (bool) preg_match(self::DOOR_WORDS, $part) => self::DOOR,
            default => null,
        };
    }
}
