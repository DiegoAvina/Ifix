<?php

namespace App\Console\Commands;

use App\Models\Shipping\ShippingBox;
use Illuminate\Console\Command;

/**
 * Da de alta las cajas SIMULADAS propuestas para cotizaciones de prueba
 * mientras no hay cajas físicas. Medidas y pesos supuestos (cartón
 * corrugado sencillo, con relleno). Nunca toca cajas reales y no duplica:
 * si ya existe una simulada con el mismo nombre, la deja como está.
 */
class EnviaSimulatedBoxes extends Command
{
    public const BOXES = [
        ['name' => 'Chica (propuesta)', 'length_cm' => 22, 'width_cm' => 15, 'height_cm' => 10, 'weight_kg' => 0.15, 'max_weight_kg' => 2, 'position' => 101],
        ['name' => 'Mediana (propuesta)', 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 15, 'weight_kg' => 0.30, 'max_weight_kg' => 5, 'position' => 102],
        ['name' => 'Grande (propuesta)', 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 20, 'weight_kg' => 0.50, 'max_weight_kg' => 10, 'position' => 103],
    ];

    protected $signature = 'envia:cajas-simuladas {--simular : Solo muestra qué se crearía}';

    protected $description = 'Crea las cajas SIMULADAS propuestas (solo para cotizaciones de prueba)';

    public function handle(): int
    {
        $rows = [];
        $created = 0;

        foreach (self::BOXES as $box) {
            $exists = ShippingBox::query()->where('is_test', true)->where('name', $box['name'])->exists();

            if (! $exists && ! $this->option('simular')) {
                ShippingBox::query()->create($box + ['active' => true, 'is_test' => true]);
                $created++;
            }

            $rows[] = [
                'SIMULADA · '.$box['name'],
                "{$box['length_cm']} × {$box['width_cm']} × {$box['height_cm']} cm",
                $box['weight_kg'].' kg',
                $box['max_weight_kg'].' kg',
                $exists ? 'ya existe' : ($this->option('simular') ? 'se crearía' : 'creada'),
            ];
        }

        $this->table(['Caja', 'Medidas', 'Vacía', 'Máximo', 'Acción'], $rows);
        $this->warn('Cajas SIMULADAS: solo para envia:cotizar-prueba. Los pedidos reales no las usan y no permiten comprar guías.');
        $this->info($this->option('simular') ? 'Simulación: no se creó nada.' : "{$created} cajas simuladas creadas.");

        return self::SUCCESS;
    }
}
