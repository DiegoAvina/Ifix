<?php

namespace App\Console\Commands;

use App\Exceptions\Shipping\EnviaException;
use App\Services\Shipping\Envia\EnviaClient;
use Illuminate\Console\Command;

/**
 * Revisa la conexión con Envia.com sin gastar saldo: configuración,
 * token (lista de paqueterías) y consulta de un código postal.
 *
 *   php artisan envia:verificar
 *   php artisan envia:verificar --cp=64060
 */
class EnviaCheck extends Command
{
    protected $signature = 'envia:verificar {--cp= : Código postal a consultar (por omisión, el de origen de "Ajustes de envío")}';

    protected $description = 'Revisa la configuración y la conexión con Envia.com (no genera guías)';

    public function handle(EnviaClient $envia): int
    {
        $problems = 0;

        $this->line('<options=bold>Configuración</>');
        $this->line('  Ambiente: '.($envia->isSandbox() ? 'PRUEBAS (sandbox)' : '<fg=yellow>REAL (producción)</>'));
        $this->line('  Envíos: '.config('envia.base_url'));
        $this->line('  Administración: '.config('envia.queries_url'));
        $this->line('  Generar/cancelar guías: '.(app(\App\Services\Shipping\Envia\EnviaClient::class)->labelsAllowed() ? '<fg=yellow>ACTIVADO</> (panel)' : 'desactivado (panel)'));

        if (! $envia->isConfigured()) {
            $this->line('  <fg=red>✗</> Falta ENVIA_TOKEN en el .env.');
            $problems++;
        } elseif ($envia->isSandbox() !== str_contains(config('envia.queries_url'), '.test.')) {
            $this->line('  <fg=red>✗</> ENVIA_BASE_URL y ENVIA_QUERIES_URL apuntan a ambientes distintos.');
            $problems++;
        } else {
            $this->line('  <fg=green>✓</> Token configurado (no se muestra).');
        }

        $this->newLine();
        $this->line('<options=bold>Paqueterías disponibles (México)</>');

        if ($envia->isConfigured()) {
            try {
                $carriers = collect($envia->carriers())
                    ->filter(fn ($carrier) => (bool) ($carrier['active'] ?? true))
                    ->pluck('name')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values();

                $this->line('  <fg=green>✓</> '.$carriers->count().' paquetería(s): '.$carriers->implode(', '));
            } catch (EnviaException $e) {
                $this->line("  <fg=red>✗</> {$e->getMessage()}");
                $problems++;
            }
        } else {
            $this->line('  (se omite: sin token)');
        }

        $this->newLine();
        $postcode = (string) ($this->option('cp') ?: \App\Models\Shipping\ShippingSetting::current()->origin_postcode);
        $this->line("<options=bold>Código postal {$postcode}</>");

        try {
            $place = $envia->zipcode($postcode)[0] ?? null;

            if ($place) {
                $this->line(sprintf(
                    '  <fg=green>✓</> %s, %s (clave de estado: %s) · %d colonia(s)',
                    $place['locality'] ?? '?',
                    $place['state']['name'] ?? '?',
                    $place['state']['code']['2digit'] ?? '?',
                    count($place['suburbs'] ?? []),
                ));
            } else {
                $this->line('  <fg=red>✗</> Envia no conoce ese código postal.');
                $problems++;
            }
        } catch (EnviaException $e) {
            $this->line("  <fg=red>✗</> {$e->getMessage()}");
            $problems++;
        }

        $this->newLine();
        $problems === 0
            ? $this->info('Conexión con Envia correcta.')
            : $this->error("{$problems} problema(s).");

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
