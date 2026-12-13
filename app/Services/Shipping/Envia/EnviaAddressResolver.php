<?php

namespace App\Services\Shipping\Envia;

use Illuminate\Support\Facades\Cache;

/**
 * Datos oficiales de un código postal según Envia (geocodes): ciudad,
 * estado con la clave que pide el API (state.code.2digit, p. ej. "JA") y
 * colonias. Corrige direcciones capturadas a mano (p. ej. ciudad "Mexico"
 * con un C.P. de Guadalajara). Se guarda en caché 30 días por C.P.
 */
class EnviaAddressResolver
{
    public function __construct(private EnviaClient $envia) {}

    /**
     * @return array{postcode: string, city: string, state: string, state_name: string, districts: string[]}|null
     */
    public function place(?string $postcode): ?array
    {
        $postcode = preg_replace('/\D/', '', (string) $postcode);

        if (strlen($postcode) !== 5) {
            return null;
        }

        $key = "envia.zipcode.MX.{$postcode}";

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $item = $this->envia->zipcode($postcode)[0] ?? null;
        $state = $item['state']['code']['2digit'] ?? null;

        if (! $item || ! is_string($state) || $state === '') {
            return null;
        }

        $place = [
            'postcode' => $postcode,
            'city' => (string) ($item['locality'] ?? ''),
            'state' => strtoupper($state),
            'state_name' => (string) ($item['state']['name'] ?? ''),
            'districts' => array_values(array_filter(array_map(
                fn ($suburb) => is_string($suburb) ? $suburb : ($suburb['name'] ?? null),
                (array) ($item['suburbs'] ?? []),
            ), 'is_string')),
        ];

        // Solo se guardan C.P. encontrados: uno inexistente se vuelve a consultar.
        Cache::put($key, $place, now()->addDays(30));

        return $place;
    }
}
