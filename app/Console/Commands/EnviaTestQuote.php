<?php

namespace App\Console\Commands;

use App\Services\Shipping\Envia\TestQuoteRunner;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Cotizaciones de PRUEBA en el sandbox de Envia con los pesos/medidas
 * estimados y cajas reales o SIMULADAS, sin pedidos. Solo consulta
 * precios: nunca genera guías. Cada cotización queda en envia_quotes con
 * purpose "test" (no sirve para comprar guías).
 *
 *   php artisan envia:cotizar-prueba --sku=IFX-AXID-1L:2 --sku=IFX-NANO-500 --cp=44720
 *   php artisan envia:cotizar-prueba --matriz --cp=44720 --cp=64000
 *   php artisan envia:cotizar-prueba --todos-los-sku --cp=44720
 */
class EnviaTestQuote extends Command
{
    /**
     * Pedidos típicos para --matriz (SKU => cantidad).
     */
    public const MATRIX = [
        'Un producto chico' => ['IFX-GRF-COAT-30' => 1],
        'Un producto de 500 ml' => ['IFX-NANO-500' => 1],
        'Un producto de 1 L' => ['IFX-AXID-1L' => 1],
        'Dos de 1 L' => ['IFX-POWER-1L' => 1, 'IFX-MAPC-1L' => 1],
        'Pedido mixto' => ['IFX-FOAM-1L' => 1, 'IFX-NANO-500' => 1, 'IFX-CERA-SIL-200' => 1, 'IFX-MICROFIBRA' => 1],
        'Pedido grande' => ['IFX-FOAM-1L' => 4, 'IFX-HEAVY-500' => 2],
    ];

    protected $signature = 'envia:cotizar-prueba
        {--sku=* : SKU o SKU:cantidad (se puede repetir)}
        {--cp=* : C.P. de destino (se puede repetir)}
        {--matriz : Cotiza los pedidos típicos de prueba}
        {--todos-los-sku : Cotiza cada SKU del catálogo por separado}
        {--estrategia= : cheapest, fastest o balanced (por omisión, el del panel)}
        {--max=30 : Máximo de escenarios × C.P. por corrida}';

    protected $description = 'Cotización de PRUEBA en sandbox con datos estimados (no genera guías)';

    public function handle(TestQuoteRunner $runner): int
    {
        try {
            $runner->ensureSandbox();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $scenarios = $this->scenarios();
        $postcodes = array_values(array_filter((array) $this->option('cp'))) ?: ['44720'];

        if ($scenarios === []) {
            $this->error('Indica productos con --sku=SKU[:cantidad], o usa --matriz o --todos-los-sku.');

            return self::FAILURE;
        }

        $runs = [];
        foreach ($scenarios as $label => $items) {
            foreach ($postcodes as $postcode) {
                $runs[] = [$label, $items, (string) $postcode];
            }
        }

        $max = max(1, (int) $this->option('max'));
        if (count($runs) > $max) {
            $this->warn(count($runs)." escenarios × C.P.; solo se corren los primeros {$max} (usa --max para cambiarlo).");
            $runs = array_slice($runs, 0, $max);
        }

        $this->warn('COTIZACIÓN DE PRUEBA · sandbox de Envia · datos estimados · no genera guías.');

        $summary = [];
        foreach ($runs as [$label, $items, $postcode]) {
            $summary[] = $this->runOne($runner, $label, $items, $postcode);
        }

        $this->newLine();
        $this->info('Resumen');
        $this->table(['Escenario', 'C.P.', 'Estado', 'Caja', 'Paquete', 'Elegida', 'Costo real', 'Cobra checkout', 'Margen', 'Cotización'], $summary);

        return self::SUCCESS;
    }

    private function runOne(TestQuoteRunner $runner, string $label, array $items, string $postcode): array
    {
        $this->newLine();
        $this->line("<options=bold>{$label}</> → C.P. {$postcode}: ".collect($items)->map(fn ($qty, $sku) => $qty > 1 ? "{$sku} ×{$qty}" : $sku)->implode(', '));

        try {
            $result = $runner->run($items, $postcode, $this->option('estrategia') ?: null, $label);
        } catch (Throwable $e) {
            $this->error('  '.$e->getMessage());

            return [$label, $postcode, 'error', '—', '—', '—', '—', '—', '—', '—'];
        }

        if ($result['readiness'] !== TestQuoteRunner::READY) {
            foreach ($result['reasons'] as $reason) {
                $this->warn('  Faltan datos: '.$reason);
            }

            return [$label, $postcode, 'faltan datos', '—', '—', '—', '—', '—', '—', '—'];
        }

        $decision = $result['selection'];
        $quote = $result['quote'];
        $this->line('  Listo para cotización de prueba · '.$decision['box'].($decision['box_simulated'] ? ' <fg=red>[SIMULADA]</>' : '').' · paquete '.$this->n($decision['package_kg']).' kg');

        $rows = [];
        foreach ($decision['candidates'] as $position => $candidate) {
            $rows[] = [$position === 0 ? 'Elegida' : 'Candidata', $candidate['carrier'].' · '.$candidate['service'], $this->money($candidate['price']), $candidate['days'] ?? '—', $candidate['score'] ?? '—'];
        }
        foreach ($decision['excluded'] as $excluded) {
            $rows[] = ['Descartada: '.$excluded['why'], $excluded['carrier'].' · '.$excluded['service'], $this->money($excluded['price']), $excluded['days'] ?? '—', '—'];
        }
        if ($rows !== []) {
            $this->table(['Resultado', 'Paquetería · servicio', 'Precio', 'Días', 'Puntuación'], $rows);
        }

        foreach ($quote->carrier_errors ?? [] as $carrier => $error) {
            $this->line("  <fg=yellow>{$carrier}</>: {$error}");
        }

        $costs = $decision['costs'];
        $chosen = $decision['selected_option'];

        if (! $chosen) {
            $this->warn('  Ninguna opción cumple el criterio: '.$decision['reason']);
        }

        return [
            $label,
            $postcode,
            'cotizado',
            ($decision['box_simulated'] ? 'SIMULADA · ' : '').explode(' · ', $decision['box'])[$decision['box_simulated'] ? 1 : 0],
            $this->n($decision['package_kg']).' kg',
            $chosen ? $chosen['carrier'].' · '.$chosen['service'] : '—',
            $costs ? $this->money($costs['real_cost']) : '—',
            $this->money($decision['checkout']['charge']).($decision['checkout']['free_shipping'] ? ' (gratis)' : ''),
            $costs ? $this->money($costs['margin']) : '—',
            '#'.$quote->id,
        ];
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function scenarios(): array
    {
        $scenarios = [];

        $custom = [];
        foreach ((array) $this->option('sku') as $value) {
            [$sku, $qty] = array_pad(explode(':', (string) $value, 2), 2, 1);
            if (trim($sku) !== '') {
                $custom[trim($sku)] = ($custom[trim($sku)] ?? 0) + max(1, (int) $qty);
            }
        }
        if ($custom !== []) {
            $scenarios['Escenario'] = $custom;
        }

        if ($this->option('matriz')) {
            $scenarios += self::MATRIX;
        }

        if ($this->option('todos-los-sku')) {
            foreach (array_keys(config('product_weights', [])) as $sku) {
                $scenarios[$sku] = [$sku => 1];
            }
        }

        return $scenarios;
    }

    private function money(mixed $value): string
    {
        return '$'.number_format((float) $value, 2);
    }

    private function n(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.') ?: '0';
    }
}
