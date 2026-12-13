<?php

namespace App\Filament\Resources\EnviaShipmentResource\Pages;

use App\Filament\Resources\EnviaShipmentResource;
use App\Filament\Resources\EnviaShipmentResource\Widgets\ShipmentSummary;
use App\Models\Shipping\EnviaShipment;
use App\Services\Shipping\Envia\ShipmentReport;
use Filament\Actions;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListEnviaShipments extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = EnviaShipmentResource::class;

    protected ?string $subheading = 'Cuánto costó cada guía, cuánto pagó el cliente y si se ganó o se perdió. Haz clic en una fila para abrir el pedido.';

    /**
     * Pestañas por lo que hay que hacer con cada guía (mismo criterio que el
     * filtro "Rastreo"). El número es de todas las guías, sin los filtros.
     */
    public function getTabs(): array
    {
        $tab = fn (string $label, ?string $group, ?string $color = null) => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query) => EnviaShipmentResource::trackingQuery($query, $group))
            ->badge($group ? EnviaShipmentResource::trackingQuery(EnviaShipment::query(), $group)->count() ?: null : null)
            ->badgeColor($color);

        return [
            'all' => $tab('Todas', null),
            'pending' => $tab('Por entregar a la paquetería', 'pending', 'warning'),
            'transit' => $tab('En camino', 'transit', 'info'),
            'delivered' => $tab('Entregadas', 'delivered', 'success'),
            'review' => $tab('Con problema', 'review', 'danger'),
        ];
    }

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
