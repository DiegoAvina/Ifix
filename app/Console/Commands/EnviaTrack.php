<?php

namespace App\Console\Commands;

use App\Services\Shipping\Envia\EnviaClient;
use App\Services\Shipping\Envia\EnviaTrackingService;
use Illuminate\Console\Command;

/**
 * Respaldo del webhook de rastreo: consulta en Envia (/ship/generaltrack/,
 * solo lectura) las guías generadas y no entregadas que no se han revisado
 * en las últimas horas, y aplica su estado con las mismas reglas que el
 * webhook. Lo corre el scheduler (routes/console.php).
 */
class EnviaTrack extends Command
{
    protected $signature = 'envia:rastrear
        {--guia=* : Rastrear solo estas guías (ignora el intervalo)}
        {--limite=20 : Máximo de guías por corrida}';

    protected $description = 'Consulta en Envia el estado de las guías no entregadas (respaldo del webhook)';

    public function handle(EnviaTrackingService $tracking, EnviaClient $client): int
    {
        if (! $client->isConfigured()) {
            $this->warn('Falta ENVIA_TOKEN: no se consulta nada.');

            return self::SUCCESS;
        }

        $summary = $tracking->poll(
            array_values(array_filter(array_map('trim', (array) $this->option('guia')))),
            (int) $this->option('limite'),
        );

        if ($summary['checked'] === 0 && $summary['errors'] === []) {
            $this->info('No hay guías por rastrear.');

            return self::SUCCESS;
        }

        $this->info("{$summary['checked']} consultadas · {$summary['applied']} con cambio · {$summary['unchanged']} sin cambio · {$summary['missing']} sin respuesta de Envia");

        foreach ($summary['errors'] as $error) {
            $this->error($error);
        }

        return $summary['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
