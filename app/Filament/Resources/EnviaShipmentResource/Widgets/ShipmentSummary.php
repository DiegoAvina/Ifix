<?php

namespace App\Filament\Resources\EnviaShipmentResource\Widgets;

use App\Filament\Resources\EnviaShipmentResource\Pages\ListEnviaShipments;
use App\Models\Shipping\EnviaShipment;
use App\Services\Shipping\Envia\ShipmentReport;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\Widget;

/**
 * Resumen de la página "Envíos" con los mismos filtros que la tabla.
 */
class ShipmentSummary extends Widget
{
    use InteractsWithPageTable;

    protected static string $view = 'filament.envia.shipment-summary';

    protected int|string|array $columnSpan = 'full';

    protected function getTablePage(): string
    {
        return ListEnviaShipments::class;
    }

    protected function getViewData(): array
    {
        $environment = $this->tableFilters['environment']['value'] ?? null;

        return [
            'summary' => app(ShipmentReport::class)->summary($this->getPageTableQuery()),
            // Alerta: intentos por verificar en el ambiente elegido, aunque el filtro de estado los oculte.
            'toVerify' => EnviaShipment::query()
                ->whereIn('status', [EnviaShipment::AMBIGUOUS, EnviaShipment::PENDING])
                ->when($environment === 'real', fn ($q) => $q->where('sandbox', false))
                ->when($environment === 'sandbox', fn ($q) => $q->where('sandbox', true))
                ->count(),
        ];
    }
}
