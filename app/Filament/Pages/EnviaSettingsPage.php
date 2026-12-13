<?php

namespace App\Filament\Pages;

use App\Exceptions\Shipping\EnviaException;
use App\Filament\Support\StaffAccess;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\ShippingSetting;
use App\Services\Shipping\Envia\EnviaAddressResolver;
use App\Services\Shipping\Envia\EnviaClient;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;

/**
 * Configuración de Envia: remitente, paqueterías a cotizar y costo de
 * manejo. El token y el ambiente (pruebas / real) van en el .env.
 */
class EnviaSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-paper-airplane';

    protected static ?string $navigationLabel = 'Envia';

    protected static ?string $navigationGroup = 'Tienda en línea';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Envia (paqueterías)';

    protected static ?string $slug = 'envia';

    protected static string $view = 'filament.pages.shipping-settings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return StaffAccess::any('settings');
    }

    public function mount(): void
    {
        $setting = EnviaSetting::query()->firstOrNew();

        $this->form->fill($setting->toArray() + [
            'origin_branch_codes' => collect($setting->origin_branches ?? [])
                ->map(fn ($branch) => is_array($branch) ? ($branch['code'] ?? null) : null)
                ->all(),
            'carriers' => [],
            'package_content' => 'Productos para detallado automotriz',
            'handling_cost' => 0,
            'auto_prepare' => true,
            'selection_strategy' => 'cheapest',
            'excluded_services' => [],
            'exclude_branch_delivery' => true,
            'exclude_branch_pickup' => true,
            'notify_customers' => false,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->statePath('data')
            ->schema([
                Forms\Components\Section::make('Compra de guías')
                    ->description('Apagada: solo se cotiza, nadie puede comprar guías ni se gasta saldo. Encendida: el personal con permiso de pedidos puede comprar guías desde el pedido. Se prende y apaga con el botón de arriba.')
                    ->schema([
                        Forms\Components\Placeholder::make('labels_status')
                            ->hiddenLabel()
                            ->content(fn () => $this->labelsStatusHtml()),
                    ]),

                Forms\Components\Section::make('Conexión')
                    ->schema([
                        Forms\Components\Placeholder::make('status')
                            ->hiddenLabel()
                            ->content(fn () => $this->statusHtml()),
                    ]),

                Forms\Components\Section::make('Paqueterías')
                    ->description('Se cotizan todas al mismo tiempo. Usa el identificador de Envia (p. ej. fedex, dhl, estafeta).')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TagsInput::make('carriers')
                            ->label('Paqueterías a cotizar')
                            ->placeholder('Escribe y presiona Enter')
                            ->suggestions(fn () => $this->carrierSuggestions())
                            ->splitKeys(['Tab', ','])
                            ->nestedRecursiveRules(['regex:/^[a-z0-9_-]+$/i'])
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('package_content')
                            ->label('Contenido del paquete')
                            ->helperText('Descripción que se declara a la paquetería.')
                            ->required()
                            ->maxLength(100),
                        Forms\Components\TextInput::make('handling_cost')
                            ->label('Costo de manejo por envío')
                            ->helperText('Caja, relleno, cinta, tiempo… Se suma al precio de Envia para compararlo con lo que pagó el cliente.')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('$')
                            ->required(),
                    ]),

                Forms\Components\Section::make('Selección automática')
                    ->description('Al confirmarse el pago se elige la caja, se cotiza y se escoge la paquetería con estos criterios. No compra guías.')
                    ->columns(2)
                    ->schema([
                        Forms\Components\Toggle::make('auto_prepare')
                            ->label('Preparar el envío al confirmarse el pago')
                            ->helperText('Si hay productos sin peso, ninguna caja sirve o algo no cuadra, el pedido queda en "Requiere revisión".')
                            ->inline(false),
                        Forms\Components\Select::make('selection_strategy')
                            ->label('Criterio')
                            ->options(EnviaSetting::STRATEGIES)
                            ->required(),
                        Forms\Components\Toggle::make('exclude_branch_delivery')
                            ->label('No elegir entregas en sucursal')
                            ->helperText('Descarta servicios donde el cliente recoge en sucursal ("ocurre").')
                            ->inline(false),
                        Forms\Components\Toggle::make('exclude_branch_pickup')
                            ->label('No elegir servicios que requieren llevar el paquete a sucursal')
                            ->helperText('Servicios "Sucursal a puerta" (IFIX lleva el paquete a la sucursal). Apágalo para usarlos en las paqueterías con sucursal de origen configurada (abajo). Sin sucursal nunca se compran.')
                            ->inline(false),
                        Forms\Components\TextInput::make('max_label_price')
                            ->label('Precio máximo por guía')
                            ->helperText('Opcional. Opciones más caras se descartan.')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('$'),
                        Forms\Components\TagsInput::make('excluded_services')
                            ->label('Paqueterías o servicios excluidos')
                            ->helperText('Paquetería completa (dhl) o un servicio (paquetexpress:ground_do). Las que solo cotizan se excluyen solas.')
                            ->placeholder('Escribe y presiona Enter')
                            ->splitKeys(['Tab', ','])
                            ->nestedRecursiveRules(['regex:/^[A-Za-z0-9_-]+(:[A-Za-z0-9_.-]+)?$/'])
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Avisos al cliente')
                    ->description('Correos automáticos cuando el rastreo cambia el pedido: "Va en camino" (con paquetería, número de guía y enlace de rastreo) al recoger la paquetería el paquete, y "Fue entregado" al entregarse. Uno de cada tipo por pedido. Las incidencias no se avisan: quedan en revisión.')
                    ->schema([
                        Forms\Components\Toggle::make('notify_customers')
                            ->label('Avisar al cliente por correo')
                            ->helperText('Con guías de pruebas (sandbox) nunca se escribe al cliente, aunque esté encendido.')
                            ->inline(false),
                    ]),

                Forms\Components\Section::make('Remitente')
                    ->description('Desde donde salen los paquetes. Para cotizar basta el código postal; para generar guías se necesitan todos los datos marcados.')
                    ->columns(2)
                    ->schema([
                        Forms\Components\TextInput::make('sender_name')->label('Nombre de contacto')->maxLength(100),
                        Forms\Components\TextInput::make('sender_company')->label('Empresa')->maxLength(100),
                        Forms\Components\TextInput::make('sender_phone')->label('Teléfono')->tel()->maxLength(30),
                        Forms\Components\TextInput::make('sender_email')->label('Correo')->email()->maxLength(150),
                        Forms\Components\TextInput::make('sender_street')->label('Calle')->maxLength(150),
                        Forms\Components\TextInput::make('sender_number')->label('Número')->maxLength(30),
                        Forms\Components\TextInput::make('sender_district')->label('Colonia')->maxLength(150),
                        Forms\Components\TextInput::make('sender_postcode')
                            ->label('Código postal')
                            ->helperText('Si lo dejas vacío se usa el C.P. de "Ajustes de envío".')
                            ->regex('/^\d{5}$/'),
                        Forms\Components\TextInput::make('sender_city')
                            ->label('Ciudad')
                            ->helperText('Vacío: se llena solo con el código postal al guardar.')
                            ->maxLength(150),
                        Forms\Components\TextInput::make('sender_state')
                            ->label('Estado (clave)')
                            ->helperText('Clave de 2 o 3 letras que usa Envia (p. ej. JA). Vacío: se llena solo con el código postal.')
                            ->regex('/^[A-Za-z]{2,3}$/')
                            ->maxLength(3),
                        Forms\Components\TextInput::make('sender_reference')
                            ->label('Referencias')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Sucursales de origen')
                    ->description('Para servicios "Sucursal a puerta": IFIX lleva el paquete a esta sucursal (más barato que la recolección a domicilio). Sin sucursal, esos servicios no se compran. Lista de Envia: sucursales que reciben paquetes, de la más cercana al C.P. del remitente. Guarda primero las paqueterías.')
                    ->collapsible()
                    ->schema(fn () => $this->originBranchFields()),
            ]);
    }

    /**
     * Un selector por paquetería guardada (las sucursales son de cada una).
     *
     * @return array<int, Forms\Components\Component>
     */
    private function originBranchFields(): array
    {
        $carriers = EnviaSetting::current()->carrierList();

        if ($carriers === []) {
            return [Forms\Components\Placeholder::make('no_carriers')->hiddenLabel()->content('Primero guarda las paqueterías a cotizar.')];
        }

        return collect($carriers)->map(function (string $carrier) {
            $saved = EnviaSetting::current()->originBranch($carrier);
            $branches = $this->branchOptions($carrier);
            $options = collect($branches)->mapWithKeys(fn (array $b) => [$b['code'] => sprintf(
                '%s · %s%s — %s',
                $b['code'],
                $b['name'],
                $b['distance_km'] !== null ? ' · '.$b['distance_km'].' km' : '',
                $b['address'],
            )])->all();

            // La guardada se ve aunque Envia no responda en este momento.
            if ($saved && ! isset($options[$saved['code']])) {
                $options[$saved['code']] = $saved['code'].' · '.$saved['name'].' — '.$saved['address'].' (guardada)';
            }

            return Forms\Components\Select::make('origin_branch_codes.'.$carrier)
                ->label('Sucursal '.ucfirst($carrier))
                ->options($options)
                ->searchable()
                ->placeholder($branches === [] && ! $saved ? 'Envia no devolvió sucursales para esta paquetería' : 'Sin sucursal (no se usan sus servicios "Sucursal a puerta")')
                ->helperText($saved
                    ? 'Horario: '.($saved['hours'] ?? 'Envia no lo informa; confírmalo con la sucursal.')
                    : null);
        })->all();
    }

    /**
     * Sucursales que reciben paquetes, por paquetería y C.P. (1 h en caché).
     *
     * @return array<int, array>
     */
    private function branchOptions(string $carrier, bool $fresh = false): array
    {
        $envia = app(EnviaClient::class);
        $settings = EnviaSetting::current();
        $postcode = (string) ($settings->sender_postcode ?: ShippingSetting::current()->origin_postcode);

        if ($postcode === '') {
            return [];
        }

        $key = 'envia.branches.'.strtolower($carrier).'.'.$postcode.'.'.($envia->isSandbox() ? 'test' : 'prod');

        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        try {
            $branches = $envia->originBranches($carrier, $postcode);
        } catch (EnviaException) {
            return [];
        }

        Cache::put($key, $branches, now()->addHour());

        return $branches;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggle_labels')
                ->label(fn () => EnviaSetting::current()->labels_enabled ? 'Apagar compra de guías' : 'Encender compra de guías')
                ->icon(fn () => EnviaSetting::current()->labels_enabled ? 'heroicon-o-pause-circle' : 'heroicon-o-play-circle')
                ->color(fn () => EnviaSetting::current()->labels_enabled ? 'gray' : (app(EnviaClient::class)->isSandbox() ? 'primary' : 'danger'))
                ->requiresConfirmation()
                ->modalHeading(fn () => EnviaSetting::current()->labels_enabled
                    ? '¿Apagar la compra de guías?'
                    : (app(EnviaClient::class)->isSandbox() ? '¿Encender la compra de guías de PRUEBA?' : '¿Encender la compra de guías REALES?'))
                ->modalDescription(fn () => EnviaSetting::current()->labels_enabled
                    ? 'Nadie podrá comprar guías hasta que la vuelvas a encender. Las guías ya compradas no cambian y el rastreo sigue funcionando.'
                    : (app(EnviaClient::class)->isSandbox()
                        ? 'Ambiente de pruebas: las guías no son reales y se cobran del saldo de pruebas.'
                        : 'Ambiente REAL: cada guía que se compre se cobra de tu saldo de Envia y la paquetería la recibe como un envío real.'))
                ->modalSubmitActionLabel(fn () => EnviaSetting::current()->labels_enabled ? 'Sí, apagar' : 'Sí, encender')
                ->modalIconColor(fn () => ! EnviaSetting::current()->labels_enabled && ! app(EnviaClient::class)->isSandbox() ? 'danger' : 'warning')
                ->action(function () {
                    $staff = auth('staff')->user();
                    $enabled = ! EnviaSetting::current()->labels_enabled;
                    EnviaSetting::switchLabels($enabled, $staff ? trim($staff->first_name.' '.$staff->last_name) : null);

                    Notification::make()
                        ->title($enabled ? 'Compra de guías encendida' : 'Compra de guías apagada')
                        ->color($enabled ? 'success' : 'gray')
                        ->send();
                }),
        ];
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('save')->label('Guardar cambios')->submit('save'),
        ];
    }

    public function save(): void
    {
        $data = $this->form->getState();

        // Identificador oficial de Envia (distingue mayúsculas): "ampm" → "amPm".
        $official = collect($this->carrierSuggestions())->keyBy(fn (string $name) => strtolower($name));
        $data['carriers'] = collect($data['carriers'] ?? [])
            ->map(fn ($carrier) => trim((string) $carrier))
            ->filter()
            ->map(fn (string $carrier) => $official[strtolower($carrier)] ?? $carrier)
            ->unique(fn (string $carrier) => strtolower($carrier))
            ->values()
            ->all();
        $data['excluded_services'] = collect($data['excluded_services'] ?? [])
            ->map(fn ($service) => strtolower(trim((string) $service)))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $data['max_label_price'] = filled($data['max_label_price'] ?? null) ? $data['max_label_price'] : null;
        $data['sender_state'] = filled($data['sender_state'] ?? null) ? strtoupper($data['sender_state']) : null;

        $warning = null;

        // Ciudad y estado oficiales del C.P. (solo si no se capturaron).
        if (filled($data['sender_postcode'] ?? null) && (blank($data['sender_city'] ?? null) || blank($data['sender_state']))) {
            try {
                $place = app(EnviaAddressResolver::class)->place($data['sender_postcode']);

                if ($place) {
                    $data['sender_city'] = filled($data['sender_city'] ?? null) ? $data['sender_city'] : $place['city'];
                    $data['sender_state'] = $data['sender_state'] ?: $place['state'];
                } else {
                    $warning = 'Envia no reconoce el código postal del remitente; revisa el dato.';
                }
            } catch (EnviaException $exception) {
                $warning = 'No se pudo completar ciudad y estado: '.$exception->getMessage();
            }
        }

        // Sucursales de origen: solo códigos que Envia devuelve hoy para esa
        // paquetería; se guarda la copia (nombre, dirección, horario).
        $codes = array_filter((array) ($data['origin_branch_codes'] ?? []), fn ($code) => filled($code));
        unset($data['origin_branch_codes']);
        $branches = [];

        foreach ($codes as $carrier => $code) {
            $branch = collect($this->branchOptions((string) $carrier, fresh: true))->firstWhere('code', (string) $code);

            if (! $branch) {
                Notification::make()
                    ->title('No se guardó la sucursal de '.ucfirst((string) $carrier))
                    ->body("Envia no devolvió la sucursal {$code} entre las que reciben paquetes cerca del remitente. Elige otra o intenta más tarde.")
                    ->danger()
                    ->send();

                return;
            }

            $branches[strtolower((string) $carrier)] = [
                'code' => $branch['code'],
                'name' => $branch['name'],
                'address' => $branch['address'],
                'postal_code' => $branch['postal_code'],
                'city' => $branch['city'],
                'hours' => $branch['hours'],
                'saved_at' => now()->toIso8601String(),
            ];
        }

        $data['origin_branches'] = $branches;

        EnviaSetting::query()->firstOrNew()->fill($data)->save();

        $data['origin_branch_codes'] = collect($branches)->map(fn (array $branch) => $branch['code'])->all();
        $this->form->fill($data);

        Notification::make()->title('Configuración de Envia guardada')->success()->send();

        if ($warning) {
            Notification::make()->title($warning)->warning()->send();
        }
    }

    private function labelsStatusHtml(): HtmlString
    {
        $settings = EnviaSetting::current();
        $sandbox = app(EnviaClient::class)->isSandbox();
        $on = (bool) $settings->labels_enabled;

        [$color, $bg, $title, $text] = match (true) {
            ! $on => ['#6b7280', 'rgba(107,114,128,.08)', 'APAGADA', 'Solo se cotiza. Nadie puede comprar guías.'],
            $sandbox => ['#16a34a', 'rgba(22,163,74,.08)', 'ENCENDIDA (pruebas)', 'Se pueden comprar guías de prueba (sandbox): no son reales.'],
            default => ['#dc2626', 'rgba(220,38,38,.08)', 'ENCENDIDA (REAL)', 'Cada guía que se compre se cobra de tu saldo de Envia.'],
        };

        $who = $settings->labels_toggled_at
            ? '<div style="margin-top:.25rem;font-size:.8rem;opacity:.7">'.($on ? 'Encendida' : 'Apagada')
                .($settings->labels_toggled_by ? ' por '.e($settings->labels_toggled_by) : '')
                .' el '.$settings->labels_toggled_at->timezone(config('app.timezone'))->format('d/m/Y H:i').'.</div>'
            : '';

        return new HtmlString('<div style="border-left:4px solid '.$color.';background:'.$bg.';border-radius:.5rem;padding:.65rem .85rem">'
            .'<div style="font-weight:700;color:'.$color.'">Compra de guías: '.$title.'</div>'
            .'<div style="margin-top:.15rem">'.$text.'</div>'.$who.'</div>');
    }

    private function statusHtml(): HtmlString
    {
        $envia = app(EnviaClient::class);

        $line = fn (string $text, bool $ok) => '<div style="display:flex;gap:.5rem;align-items:baseline;margin:.15rem 0">'
            .'<span style="font-weight:700;color:'.($ok ? '#16a34a' : '#d97706').'">'.($ok ? '✓' : '!').'</span>'
            .'<span>'.e($text).'</span></div>';

        $missing = EnviaSetting::current()->missingSenderFields();

        return new HtmlString(implode('', [
            $line($envia->isConfigured() ? 'Token configurado en el servidor.' : 'Falta el token (ENVIA_TOKEN en el .env). Sin él no se puede cotizar.', $envia->isConfigured()),
            $line($envia->isSandbox() ? 'Ambiente de PRUEBAS (sandbox): los precios no son reales.' : 'Ambiente REAL.', true),
            $line($missing ? 'Faltan datos del remitente para generar guías: '.implode(', ', $missing).'.' : 'Datos del remitente completos.', ! $missing),
            $line('Servicios que solo cotizan (no se ofrecen al generar guía): '
                .implode(', ', array_unique([...EnviaSetting::DOCUMENTED_QUOTE_ONLY, ...(EnviaSetting::current()->quote_only_services ?? [])]))
                .'. Se agregan solos cuando Envia rechaza un servicio con el código 1172.', true),
            $line(($branches = collect(EnviaSetting::current()->origin_branches ?? [])->filter(fn ($b) => is_array($b) && filled($b['code'] ?? null)))->isEmpty()
                ? 'Sin sucursales de origen: los servicios "Sucursal a puerta" no se compran.'
                : 'Sucursales de origen: '.$branches->map(fn (array $b, string $carrier) => ucfirst($carrier).' '.$b['code'].' ('.$b['name'].')')->implode(', ')
                    .(EnviaSetting::current()->exclude_branch_pickup ? '. Sus servicios "Sucursal a puerta" siguen excluidos de la selección automática (ver Selección automática).' : '. Sus servicios "Sucursal a puerta" se pueden elegir.'), true),
            $line(EnviaSetting::current()->notify_customers
                ? 'Avisos al cliente por correo encendidos ("Va en camino" y "Fue entregado")'.($envia->isSandbox() ? '; con guías de pruebas no se envían.' : '.')
                : 'Avisos al cliente por correo apagados.', true),
            $line('Servicios aprendidos que requieren sucursal de origen (error 1127): '
                .(($learned = EnviaSetting::current()->branch_required_services ?? []) ? implode(', ', $learned) : 'ninguno').'.', true),
        ]));
    }

    /**
     * Identificadores de paqueterías de Envia para autocompletar. Sin
     * token o si Envia falla, simplemente no hay sugerencias.
     *
     * @return string[]
     */
    private function carrierSuggestions(): array
    {
        $envia = app(EnviaClient::class);

        if (! $envia->isConfigured()) {
            return [];
        }

        $key = 'envia.carriers.'.config('envia.country').'.'.($envia->isSandbox() ? 'test' : 'prod');

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        try {
            $names = collect($envia->carriers())
                ->pluck('name')
                ->filter(fn ($name) => is_string($name) && $name !== '')
                ->unique(fn (string $name) => strtolower($name))
                ->sort()
                ->values()
                ->all();
        } catch (EnviaException) {
            return [];
        }

        if ($names) {
            Cache::put($key, $names, now()->addDay());
        }

        return $names;
    }
}
