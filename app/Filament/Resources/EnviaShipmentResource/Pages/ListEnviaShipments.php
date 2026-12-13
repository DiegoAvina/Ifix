<?php

namespace App\Filament\Resources\EnviaShipmentResource\Pages;

use App\Filament\Resources\EnviaShipmentResource;
use App\Filament\Resources\EnviaShipmentResource\Widgets\ShipmentSummary;
use App\Services\Shipping\Envia\ShipmentReport;
use Filament\Actions;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListEnviaShipments extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = EnviaShipmentResource::class;

    protected ?string $subheading = 'Costos y rentabilidad de las guías. Solo lectura: lo que ya guardó IFIX (no consulta a Envia). Abre una fila para ir al pedido.';

    protected function getHeaderWidgets(): array
    {
        return [ShipmentSummary::class];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('csv')
                ->label('Descargar CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->downloadCsv()),
        ];
    }

    /**
     * Lo filtrado en la tabla. Solo la referencia del pedido: sin nombre,
     * dirección, teléfono ni correo del cliente.
     */
    public function downloadCsv(): StreamedResponse
    {
        $query = $this->getFilteredTableQuery();
        $rows = app(ShipmentReport::class)->csvRows($query);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel abre bien los acentos.
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'envios-'.now(ShipmentReport::TIMEZONE)->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
