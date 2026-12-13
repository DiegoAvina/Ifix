<?php

namespace App\Filament\Resources;

use App\Filament\Resources\EnviaShipmentResource\Pages;
use App\Filament\Support\StaffAccess;
use App\Models\Shipping\EnviaShipment;
use App\Services\Shipping\Envia\EnviaClient;
use App\Services\Shipping\Envia\ShipmentReport;
use App\Services\Shipping\Envia\TrackingStatus;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Lunar\Admin\Filament\Resources\OrderResource;

/**
 * Etapa 10: listado de guías con costos y rentabilidad. Solo lectura: no
 * genera, no cancela y no consulta a Envia.
 */
class EnviaShipmentResource extends Resource
{
    protected static ?string $model = EnviaShipment::class;

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'Envíos';

    protected static ?string $navigationGroup = 'Tienda en línea';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'envío';

    protected static ?string $pluralModelLabel = 'Envíos';

    protected static ?string $slug = 'envios';

    public static function canAccess(): bool
    {
        return StaffAccess::any('settings', 'sales:manage-orders');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $report = app(ShipmentReport::class);
        $row = fn (EnviaShipment $record) => $report->row($record);
        $money = fn (?float $value) => $value === null ? '—' : ($value < 0 ? '−' : '').'$'.number_format(abs($value), 2);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['order', 'quote']))
            ->defaultSort('id', 'desc')
            ->recordUrl(fn (EnviaShipment $record) => $record->order_id ? OrderResource::getUrl('order', ['record' => $record->order_id]) : null)
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i', ShipmentReport::TIMEZONE)
                    ->sortable(),
                Tables\Columns\TextColumn::make('order_reference')
                    ->label('Pedido')
                    ->state(fn (EnviaShipment $record) => $record->order?->reference ?? $record->order_reference ?? '#'.$record->order_id)
                    ->description(fn (EnviaShipment $record) => $record->sandbox ? 'Pruebas' : null)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $q) => $q
                        ->where('order_reference', 'like', "%{$search}%")
                        ->orWhereHas('order', fn (Builder $o) => $o->where('reference', 'like', "%{$search}%")))),
                Tables\Columns\TextColumn::make('carrier')
                    ->label('Paquetería')
                    ->state(fn (EnviaShipment $record) => $record->option['carrierDescription'] ?? ucfirst($record->carrier))
                    ->description(fn (EnviaShipment $record) => $record->option['serviceDescription'] ?? $record->service),
                Tables\Columns\TextColumn::make('tracking_number')
                    ->label('Guía')
                    ->placeholder('—')
                    ->copyable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (EnviaShipment $record) => $record->statusLabel())
                    ->color(fn (EnviaShipment $record) => $record->statusColor()),
                Tables\Columns\TextColumn::make('tracking_status')
                    ->label('Rastreo')
                    ->badge()
                    ->state(fn (EnviaShipment $record) => $record->isGenerated() ? TrackingStatus::label($record->tracking_status) : null)
                    ->color(fn (EnviaShipment $record) => TrackingStatus::color($record->tracking_status))
                    ->description(fn (EnviaShipment $record) => filled($record->tracking_review) && ! $record->delivered_at ? 'En revisión' : null)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('handoff')
                    ->label('Entrega')
                    ->state(fn (EnviaShipment $record) => ! $record->isGenerated() ? null
                        : (filled($record->origin_branch['code'] ?? null) ? 'Sucursal '.$record->origin_branch['code'] : 'Recolección'))
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('charged')
                    ->label('Cobrado al cliente')
                    ->state(fn (EnviaShipment $record) => $money($row($record)['charged']))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('total_price')
                    ->label('Pagado a Envia')
                    ->state(fn (EnviaShipment $record) => $money($row($record)['envia']))
                    ->description(fn (EnviaShipment $record) => $row($record)['envia_estimated'] ? 'cotizado' : null)
                    ->alignEnd()
                    ->sortable(),
                Tables\Columns\TextColumn::make('handling')
                    ->label('Manejo')
                    ->state(fn (EnviaShipment $record) => $money($row($record)['handling']))
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('real_cost')
                    ->label('Costo total')
                    ->state(fn (EnviaShipment $record) => $money($row($record)['real_cost']))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('margin')
                    ->label('Ganas / pierdes')
                    ->state(fn (EnviaShipment $record) => $money($row($record)['margin']))
                    ->color(fn (EnviaShipment $record) => match (true) {
                        $row($record)['margin'] === null => null,
                        $row($record)['margin'] < 0 => 'danger',
                        default => 'success',
                    })
                    ->weight('bold')
                    ->alignEnd(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('environment')
                    ->label('Ambiente')
                    ->options(['real' => 'Real', 'sandbox' => 'Pruebas (sandbox)'])
                    ->default(fn () => app(EnviaClient::class)->isSandbox() ? 'sandbox' : 'real')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'real' => $query->where('sandbox', false),
                        'sandbox' => $query->where('sandbox', true),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('state')
                    ->label('Estado de la guía')
                    ->options(['generated' => 'Generadas', 'verify' => 'Por verificar en Envia', 'failed' => 'No generadas'])
                    ->default('generated')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'generated' => $query->where('status', EnviaShipment::GENERATED),
                        'verify' => $query->whereIn('status', [EnviaShipment::AMBIGUOUS, EnviaShipment::PENDING]),
                        'failed' => $query->where('status', EnviaShipment::FAILED),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('tracking')
                    ->label('Rastreo')
                    ->options(['pending' => 'Sin recolectar', 'transit' => 'En tránsito', 'delivered' => 'Entregado', 'review' => 'En revisión'])
                    ->query(fn (Builder $query, array $data) => self::trackingQuery($query, $data['value'] ?? null)),
                Tables\Filters\SelectFilter::make('carrier')
                    ->label('Paquetería')
                    ->options(fn () => EnviaShipment::query()->distinct()->orderBy('carrier')->pluck('carrier', 'carrier')->map(fn ($c) => ucfirst((string) $c))->all()),
                Tables\Filters\Filter::make('dates')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Desde'),
                        Forms\Components\DatePicker::make('until')->label('Hasta'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $from) => $q->where('created_at', '>=', Carbon::parse($from, ShipmentReport::TIMEZONE)->startOfDay()->utc()))
                        ->when($data['until'] ?? null, fn (Builder $q, $until) => $q->where('created_at', '<=', Carbon::parse($until, ShipmentReport::TIMEZONE)->endOfDay()->utc())))
                    ->indicateUsing(fn (array $data) => array_filter([
                        ($data['from'] ?? null) ? 'Desde '.Carbon::parse($data['from'])->format('d/m/Y') : null,
                        ($data['until'] ?? null) ? 'Hasta '.Carbon::parse($data['until'])->format('d/m/Y') : null,
                    ])),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function trackingQuery(Builder $query, ?string $group): Builder
    {
        if (! $group) {
            return $query;
        }

        $query->where('status', EnviaShipment::GENERATED);
        $notDelivered = fn (Builder $q) => $q->whereNull('delivered_at')->where(fn (Builder $s) => $s->whereNull('tracking_status')->orWhere('tracking_status', '!=', TrackingStatus::DELIVERED));

        return match ($group) {
            'delivered' => $query->where(fn (Builder $q) => $q->whereNotNull('delivered_at')->orWhere('tracking_status', TrackingStatus::DELIVERED)),
            'review' => $notDelivered($query)->where(fn (Builder $q) => $q->whereNotNull('tracking_review')
                ->orWhereIn('tracking_status', ShipmentReport::trackingStatuses('review'))
                ->orWhere(fn (Builder $u) => $u->whereNotNull('tracking_status')->whereNotIn('tracking_status', array_keys(TrackingStatus::CATALOG)))),
            'transit' => $notDelivered($query)->whereNull('tracking_review')->whereIn('tracking_status', ShipmentReport::trackingStatuses('transit')),
            'pending' => $notDelivered($query)->whereNull('tracking_review')->where(fn (Builder $q) => $q->whereNull('tracking_status')
                ->orWhereIn('tracking_status', ShipmentReport::trackingStatuses('pending'))),
            default => $query,
        };
    }

    /**
     * Filament solo registra en Livewire los widgets declarados aquí; sin
     * esto el resumen falla al cargar ("This page has expired", error 419).
     */
    public static function getWidgets(): array
    {
        return [EnviaShipmentResource\Widgets\ShipmentSummary::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEnviaShipments::route('/'),
        ];
    }
}
