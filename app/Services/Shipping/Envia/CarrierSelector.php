<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use Illuminate\Support\Carbon;

/**
 * Elige la opción de una cotización según la estrategia del panel
 * (Tienda en línea → Envia):
 *  - cheapest: menor precio (por omisión).
 *  - fastest:  menos días estimados; empate → menor precio.
 *  - balanced: 50 % precio + 50 % días, ambos normalizados entre las
 *              opciones válidas; empate → menor precio.
 *
 * Descarta, con su motivo: servicios que solo cotizan (no dejan comprar
 * guía), servicios excluidos en el panel, entregas en sucursal (si así se
 * configuró) y precios arriba del máximo por guía. Devuelve el registro
 * completo para guardarlo con la preparación.
 */
class CarrierSelector
{
    /**
     * @return array{index: ?int, option: ?array, strategy: string, reason: ?string, candidates: array, excluded: array}
     */
    public function select(EnviaQuote $quote, EnviaSetting $settings): array
    {
        $strategy = array_key_exists((string) $settings->selection_strategy, EnviaSetting::STRATEGIES)
            ? $settings->selection_strategy
            : 'cheapest';
        $excludedServices = array_map('strtolower', $settings->excluded_services ?? []);
        $quotedOn = Carbon::parse($quote->created_at)->startOfDay();

        $candidates = [];
        $excluded = [];

        foreach ($quote->options ?? [] as $index => $option) {
            $key = strtolower($option['carrier'].':'.$option['service']);
            $summary = [
                'index' => $index,
                'carrier' => $option['carrierDescription'] ?? $option['carrier'],
                'service' => $option['serviceDescription'] ?? $option['service'],
                'price' => (float) $option['totalPrice'],
                'days' => $this->days($option, $quotedOn),
            ];

            $why = match (true) {
                $settings->isQuoteOnly($option['carrier'], $option['service']) => 'solo cotiza (Envia no deja comprar la guía)',
                in_array($key, $excludedServices, true) || in_array(strtolower($option['carrier']), $excludedServices, true) => 'excluido en el panel',
                $settings->exclude_branch_delivery && $this->deliversToBranch($option) => 'entrega en sucursal (el cliente tendría que recogerlo)',
                $settings->max_label_price !== null && $summary['price'] > $settings->max_label_price => 'precio arriba del máximo por guía ($'.number_format($settings->max_label_price, 2).')',
                default => null,
            };

            if ($why !== null) {
                $excluded[] = $summary + ['why' => $why];

                continue;
            }

            $candidates[] = $summary;
        }

        if ($candidates === []) {
            return [
                'index' => null,
                'option' => null,
                'strategy' => $strategy,
                'reason' => ($quote->options ?? []) === []
                    ? 'Ninguna paquetería devolvió precio.'
                    : 'Ninguna opción cumple los criterios (ver descartadas).',
                'candidates' => [],
                'excluded' => $excluded,
            ];
        }

        $candidates = $this->score($candidates, $strategy);
        $winner = $candidates[0];

        return [
            'index' => $winner['index'],
            'option' => $quote->options[$winner['index']],
            'strategy' => $strategy,
            'reason' => null,
            'candidates' => $candidates,
            'excluded' => $excluded,
        ];
    }

    /**
     * Ordena las candidatas (la primera gana) y agrega su puntuación.
     */
    private function score(array $candidates, string $strategy): array
    {
        $prices = array_column($candidates, 'price');
        $days = array_filter(array_column($candidates, 'days'), fn ($d) => $d !== null);
        [$minP, $maxP] = [min($prices), max($prices)];
        [$minD, $maxD] = $days ? [min($days), max($days)] : [0, 0];

        $normalize = fn (?float $value, float $min, float $max) => $value === null ? 1.0 : ($max > $min ? ($value - $min) / ($max - $min) : 0.0);

        $candidates = array_map(function (array $c) use ($strategy, $normalize, $minP, $maxP, $minD, $maxD) {
            $c['score'] = round(match ($strategy) {
                'fastest' => $c['days'] ?? PHP_INT_MAX,
                'balanced' => 0.5 * $normalize($c['price'], $minP, $maxP) + 0.5 * $normalize($c['days'], $minD, $maxD),
                default => $c['price'],
            }, 4);

            return $c;
        }, $candidates);

        usort($candidates, fn (array $a, array $b) => [$a['score'], $a['price']] <=> [$b['score'], $b['price']]);

        return $candidates;
    }

    /**
     * Días estimados: por la fecha de entrega que da Envia o, si no hay,
     * el mayor número de "deliveryEstimate" ("1-2 días" → 2). null = no se sabe.
     */
    private function days(array $option, Carbon $quotedOn): ?float
    {
        if (is_string($option['deliveryDate'] ?? null)) {
            try {
                return (float) max(0, $quotedOn->diffInDays(Carbon::parse($option['deliveryDate'])->startOfDay(), false));
            } catch (\Throwable) {
                // Formato inesperado: se intenta con el texto.
            }
        }

        if (is_string($option['deliveryEstimate'] ?? null) && preg_match_all('/\d+/', $option['deliveryEstimate'], $m)) {
            return (float) max(array_map('intval', $m[0]));
        }

        return null;
    }

    /**
     * El paquete llega a una sucursal ("ocurre"), no al domicilio. Envia lo
     * describe en dropOffDescription ("Puerta a sucursal", "Door - Branch");
     * si no viene, en el nombre del servicio ("Domicilio - ocurre").
     */
    private function deliversToBranch(array $option): bool
    {
        $text = mb_strtolower((string) (($option['dropOff'] ?? null) ?: ($option['serviceDescription'] ?? '')));
        $parts = preg_split('/\s+(?:a|-|→|to)\s+/u', $text);

        if (count($parts) < 2) {
            return false;
        }

        return (bool) preg_match('/sucursal|branch|ocurre/u', end($parts));
    }
}
