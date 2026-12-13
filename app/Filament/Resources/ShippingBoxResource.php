<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShippingBoxResource\Pages;
use App\Filament\Support\StaffAccess;
use App\Models\Shipping\ShippingBox;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Cajas de envío con medidas reales. El personal elige una al cotizar
 * con Envia (Envia exige largo, ancho, alto y peso del paquete).
 */
class ShippingBoxResource extends Resource
{
    protected static ?string $model = ShippingBox::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Cajas de envío';

    protected static ?string $navigationGroup = 'Tienda en línea';

    protected static ?int $navigationSort = 6;

    protected static ?string $modelLabel = 'caja de envío';

    protected static ?string $pluralModelLabel = 'Cajas de envío';

    public static function canAccess(): bool
    {
        return StaffAccess::any('settings', 'sales:manage-orders');
    }

    public static function form(Form $form): Form
    {
        $cm = fn (string $field, string $label) => Forms\Components\TextInput::make($field)
            ->label($label)
            ->numeric()
            ->minValue(0.1)
            ->maxValue(300)
            ->suffix('cm')
            ->required();

        return $form->schema([
            Forms\Components\TextInput::make('name')
                ->label('Nombre')
                ->placeholder('Ej. Mediana')
                ->required()
                ->maxLength(60),
            Forms\Components\Toggle::make('active')
                ->label('Disponible para cotizar')
                ->default(true)
                ->inline(false),
            Forms\Components\Fieldset::make('Medidas exteriores')
                ->columns(3)
                ->schema([
                    $cm('length_cm', 'Largo'),
                    $cm('width_cm', 'Ancho'),
                    $cm('height_cm', 'Alto'),
                ]),
            Forms\Components\TextInput::make('weight_kg')
                ->label('Peso de la caja vacía')
                ->helperText('Se suma al peso de los productos. Pésala con cinta y relleno si los usas siempre.')
                ->numeric()
                ->minValue(0)
                ->maxValue(100)
                ->suffix('kg')
                ->default(0)
                ->required(),
            Forms\Components\TextInput::make('max_weight_kg')
                ->label('Peso máximo recomendado')
                ->helperText('Opcional. Si el paquete lo rebasa, la cotización lo advierte.')
                ->numeric()
                ->minValue(0.1)
                ->suffix('kg'),
            Forms\Components\TextInput::make('position')
                ->label('Orden')
                ->integer()
                ->default(0),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('position')
            ->reorderable('position')
            ->emptyStateHeading('Sin cajas')
            ->emptyStateDescription('Agrega las cajas que usas para enviar, con sus medidas reales, para poder cotizar con Envia.')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Caja'),
                Tables\Columns\TextColumn::make('length_cm')
                    ->label('Medidas')
                    ->formatStateUsing(fn (ShippingBox $record) => (float) $record->length_cm.' × '.(float) $record->width_cm.' × '.(float) $record->height_cm.' cm'),
                Tables\Columns\TextColumn::make('weight_kg')->label('Peso vacía')->suffix(' kg'),
                Tables\Columns\TextColumn::make('max_weight_kg')->label('Máximo')->suffix(' kg')->placeholder('—'),
                Tables\Columns\IconColumn::make('active')->label('Disponible')->boolean(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShippingBoxes::route('/'),
            'create' => Pages\CreateShippingBox::route('/create'),
            'edit' => Pages\EditShippingBox::route('/{record}/edit'),
        ];
    }
}
