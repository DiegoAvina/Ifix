<?php

namespace App\Filament\Extensions;

use App\Exceptions\Shipping\EnviaException;
use App\Filament\Resources\ShippingBoxResource;
use App\Models\Shipping\EnviaPreparation;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\ShippingBox;
use App\Models\Shipping\ShippingSetting;
use App\Services\Order\FreeShippingService;
use App\Services\Shipping\Envia\EnviaClient;
use App\Services\Shipping\Envia\EnviaLabelService;
use App\Services\Shipping\Envia\EnviaRateService;
use App\Services\Shipping\Envia\OrderPackageWeight;
use App\Services\Shipping\Envia\OrderShippingOverview;
use App\Services\Shipping\Envia\ShipmentPreparer;
use App\Services\Shipping\Envia\ShippingFixLinks;
use App\Services\Shipping\Envia\TrackingStatus;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\StaticAction;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Infolists;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Lunar\Admin\Filament\Resources\OrderResource\Pages\ManageOrder;
use Lunar\Admin\Support\Extending\ViewPageExtension;
use Lunar\Models\Order;

/**
 * Botones "Aplicar envío gratis" y "Quitar envío gratis" en el detalle del
 * pedido (panel). Solo en pedidos sin pagar, para personal que gestiona
 * pedidos.
 *
 * "Cotizar envío" y "Cotizaciones de envío": precios de Envia para el
 * pedido (solo consulta, no genera guías) y su historial. Para personal que
 * gestiona pedidos.
 *
 * "Generar guía", "Verificar intento de guía", "Etiqueta" y "Guías": compra
 * de guías con Envia (solo sandbox por ahora) y su historial; ver
 * EnviaLabelService. Recuadro "Guía de envío" en la columna derecha.
 */
class ManageOrderExtension extends ViewPageExtension
{
    public function headerActions(array $actions): array
    {
        $all = [
            Action::make('free_shipping')
                ->label('Aplicar envío gratis')
                ->icon('heroicon-o-truck')
                ->color('success')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->service()->canApply($record))
                ->requiresConfirmation()
                ->modalHeading('Aplicar envío gratis')
                ->modalDescription(fn (Order $record) => 'Se quitarán $'.number_format($record->shipping_total->decimal(), 2)
                    .' MXN de envío y el total bajará a $'.number_format($record->total->decimal() - $record->shipping_total->decimal(), 2).' MXN. '
                    .'Le enviaremos un correo al cliente con sus productos, el envío gratis y el botón para pagar.')
                ->modalSubmitActionLabel('Sí, aplicar y avisar')
                ->action(fn (Order $record, ManageOrder $livewire) => $this->run(
                    $livewire,
                    $record,
                    fn () => $this->service()->apply($record, Filament::auth()->user()),
                    fn (int $cents) => ['Envío gratis aplicado', 'Se quitaron $'.number_format($cents / 100, 2).' MXN de envío y se avisó al cliente por correo.'],
                )),

            Action::make('remove_free_shipping')
                ->label('Quitar envío gratis')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->service()->canRemove($record))
                ->requiresConfirmation()
                ->modalHeading('Quitar envío gratis')
                ->modalDescription('Se regresará el costo de envío original y el total volverá a subir. El cliente no recibe correo de este cambio.')
                ->modalSubmitActionLabel('Sí, quitar')
                ->action(fn (Order $record, ManageOrder $livewire) => $this->run(
                    $livewire,
                    $record,
                    fn () => $this->service()->remove($record, Filament::auth()->user()),
                    fn (int $cents) => ['Envío gratis quitado', 'Se regresaron $'.number_format($cents / 100, 2).' MXN de envío al pedido.'],
                )),

            Action::make('envia_quote')
                ->label('Cotizar a mano')
                ->icon('heroicon-o-calculator')
                ->color('info')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->canQuote($record))
                ->modalHeading('Cotizar envío con Envia')
                ->modalDescription('Consulta precios de las paqueterías configuradas. No genera guías ni gasta saldo.')
                ->modalSubmitActionLabel('Cotizar')
                ->modalWidth('2xl')
                ->fillForm(function (Order $record) {
                    // Primero una caja real; las SIMULADAS solo si no hay reales.
                    $box = ShippingBox::query()->active()->real()->first() ?? ShippingBox::query()->active()->first();

                    return [
                        'shipping_box_id' => $box?->id,
                        'weight_kg' => $box ? $this->suggestedWeight($record, $box) : null,
                    ];
                })
                ->form(fn (Order $record) => [
                    Forms\Components\Placeholder::make('products_weight')
                        ->label('Peso de los productos')
                        ->content(fn () => $this->productsWeightHtml($record)),
                    Forms\Components\Select::make('shipping_box_id')
                        ->label('Caja')
                        ->options(fn () => ShippingBox::query()->active()->get()->mapWithKeys(fn (ShippingBox $box) => [$box->id => $box->label()]))
                        ->helperText(fn () => ShippingBox::query()->active()->exists()
                            ? 'Las medidas de la caja se envían tal cual a Envia.'
                            : new HtmlString('No hay cajas. Agrégalas con sus medidas reales en <a href="'.e(ShippingBoxResource::getUrl('index')).'" style="text-decoration:underline">Tienda en línea → Cajas de envío</a>.'))
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set) use ($record) {
                            $box = $state ? ShippingBox::query()->find($state) : null;
                            $set('weight_kg', $box ? $this->suggestedWeight($record, $box) : null);
                        }),
                    Forms\Components\Placeholder::make('package')
                        ->label('Paquete calculado')
                        ->content(fn (Forms\Get $get) => $this->packageSummaryHtml($record, $get('shipping_box_id'))),
                    Forms\Components\TextInput::make('weight_kg')
                        ->label('Peso a cotizar')
                        ->helperText('Productos + caja vacía. Ajústalo si ya pesaste el paquete.')
                        ->numeric()
                        ->minValue(0.01)
                        ->maxValue(1000)
                        ->suffix('kg')
                        ->required(),
                ])
                ->action(function (Order $record, array $data, ManageOrder $livewire, Action $action) {
                    $box = ShippingBox::query()->active()->find($data['shipping_box_id']);

                    try {
                        if (! $box) {
                            throw new InvalidArgumentException('La caja seleccionada ya no está disponible.');
                        }

                        $quote = app(EnviaRateService::class)->quote($record, $box, (float) $data['weight_kg'], Filament::auth()->user());
                    } catch (InvalidArgumentException|EnviaException $e) {
                        Notification::make()->title('No se pudo cotizar')->body($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    if ($quote->options === []) {
                        Notification::make()->title('Ninguna paquetería devolvió precio')->body('Revisa los detalles en la tabla.')->warning()->send();
                    }

                    $livewire->replaceMountedAction('envia_quote_results');
                }),

            Action::make('envia_quote_results')
                ->label('Ver cotizaciones')
                ->icon('heroicon-o-table-cells')
                ->color('gray')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && EnviaQuote::query()->where('order_id', $record->id)->exists())
                ->modalHeading('Cotizaciones de envío')
                ->modalWidth('7xl')
                ->modalContent(fn (Order $record) => view('filament.envia.quote-results', [
                    'quotes' => $quotes = EnviaQuote::query()->where('order_id', $record->id)->with('staff')->latest('id')->limit(20)->get(),
                    // Botones para la cotización más reciente (lo que falta HOY).
                    'links' => ($latest = $quotes->first()) && ($latest->warnings || $latest->boxIsSimulated())
                        ? app(ShippingFixLinks::class)->forOrder($record, $latest->warnings ?? [], $latest)
                        : [],
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar'),

            Action::make('envia_label')
                ->label('Comprar guía')
                ->icon('heroicon-o-ticket')
                ->color('primary')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->canQuote($record) && ! $this->labels()->activeShipment($record))
                ->modalHeading(fn () => app(EnviaClient::class)->isSandbox() ? 'Generar guía (ambiente de pruebas)' : 'Generar guía')
                ->modalDescription('Compra la guía con la opción elegida de la última cotización. Envia descuenta el precio de tu saldo.')
                ->modalWidth('3xl')
                ->modalSubmitActionLabel('Comprar guía')
                ->modalSubmitAction(fn (StaticAction $action, Order $record) => $action->visible($this->labels()->blockers($record) === []))
                ->fillForm(function (Order $record) {
                    $quote = $this->labels()->latestValidQuote($record);

                    return $this->labels()->recipientDefaults($record, $quote) + [
                        'quote_id' => $quote?->id,
                        'option' => $quote ? (string) $this->defaultOption($record, $quote) : null,
                        'confirm' => false,
                    ];
                })
                ->form(function (Order $record) {
                    $blockers = $this->labels()->blockers($record);

                    if ($blockers !== []) {
                        return [
                            Forms\Components\Placeholder::make('blockers')
                                ->label('Todavía no se puede generar la guía')
                                ->content(new HtmlString('<ul style="list-style:disc;padding-left:1.25rem;color:#b91c1c">'
                                    .collect($blockers)->map(fn ($b) => '<li>'.e($b).'</li>')->implode('').'</ul>'
                                    .$this->fixLinksHtml($record, $blockers, EnviaQuote::query()->where('order_id', $record->id)->latest('id')->first()))),
                        ];
                    }

                    $quote = $this->labels()->latestValidQuote($record);
                    // Sin los servicios que Envia no deja comprar (código 1172). Los que
                    // exigen sucursal de origen se ven, deshabilitados y con el motivo.
                    $settings = EnviaSetting::current();
                    $listed = array_filter($quote->options ?? [], fn (array $option) => ! $settings->isQuoteOnly($option['carrier'], $option['service']));
                    $branchBlocked = array_filter(array_map(fn (array $option) => $settings->branchPickupBlocker($option), $listed));
                    $options = collect($listed)->mapWithKeys(fn (array $option, int $index) => [(string) $index => sprintf(
                        '%s · %s — $%s %s%s%s',
                        $option['carrierDescription'],
                        $option['serviceDescription'],
                        number_format($option['totalPrice'], 2),
                        $option['currency'],
                        $option['deliveryEstimate'] ? ' · '.$option['deliveryEstimate'] : '',
                        isset($branchBlocked[$index])
                            ? ' — No disponible: '.$branchBlocked[$index]
                            : ($settings->needsOriginBranch($option) && ($branch = $settings->originBranch($option['carrier']))
                                ? ' — Llevar a sucursal '.$branch['code'].' ('.$branch['name'].')'
                                : ''),
                    )]);
                    $price = fn (Forms\Get $get) => ($option = $quote->options[(int) $get('option')] ?? null)
                        ? '$'.number_format($option['totalPrice'], 2).' '.$option['currency']
                        : '—';

                    return [
                        Forms\Components\Hidden::make('quote_id'),
                        Forms\Components\Radio::make('option')
                            ->label('Opción de la cotización del '.$quote->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i')
                                .' ('.($quote->box['name'] ?? 'caja').', '.rtrim(rtrim(number_format($quote->weight_kg, 3, '.', ''), '0'), '.').' kg)')
                            ->options($options->all())
                            ->disableOptionWhen(fn (string $value) => isset($branchBlocked[(int) $value]))
                            ->required()
                            ->live(),
                        Forms\Components\Section::make('Destinatario')
                            ->description(sprintf(
                                'C.P. %s · %s, %s (datos oficiales del C.P. con los que se cotizó). Corrige lo que haga falta; el pedido no se modifica.',
                                $quote->destination['postcode'] ?? '',
                                $quote->destination['city'] ?? '',
                                $quote->destination['state'] ?? '',
                            ))
                            ->columns(2)
                            ->schema([
                                Forms\Components\TextInput::make('name')->label('Nombre')->required()->maxLength(100),
                                Forms\Components\TextInput::make('phone')->label('Teléfono')->required()->maxLength(30)->regex('/^\+?[0-9\s\-()]+$/'),
                                Forms\Components\TextInput::make('street')->label('Calle')->required()->maxLength(150),
                                Forms\Components\TextInput::make('number')->label('Número')->required()->maxLength(30)
                                    ->helperText('Exterior e interior, p. ej. 2247 int. 3'),
                                Forms\Components\TextInput::make('district')->label('Colonia')->required()->maxLength(150)
                                    ->datalist($quote->destination['districts'] ?? []),
                                Forms\Components\TextInput::make('email')->label('Correo')->email()->maxLength(150),
                                Forms\Components\TextInput::make('company')->label('Empresa')->maxLength(100),
                                Forms\Components\TextInput::make('reference')->label('Referencias')->maxLength(255),
                            ]),
                        Forms\Components\Placeholder::make('charge')
                            ->label('Se cobrará del saldo de Envia')
                            ->content(fn (Forms\Get $get) => new HtmlString('<strong style="font-size:1.25rem">'.e($price($get)).'</strong>'
                                .(app(EnviaClient::class)->isSandbox() ? ' <span style="color:#b45309">(saldo de pruebas)</span>' : ' <span style="color:#dc2626;font-weight:700">(guía REAL: se cobra de tu saldo)</span>'))),
                        Forms\Components\Checkbox::make('confirm')
                            ->label(fn (Forms\Get $get) => 'Confirmo la compra de esta guía por '.$price($get).'.')
                            ->accepted()
                            ->validationMessages(['accepted' => 'Confirma la compra para continuar.']),
                    ];
                })
                ->action(function (Order $record, array $data, ManageOrder $livewire, Action $action) {
                    $quote = EnviaQuote::query()->where('order_id', $record->id)->find($data['quote_id'] ?? null);

                    try {
                        if (! $quote) {
                            throw new InvalidArgumentException('La cotización ya no está disponible. Vuelve a cotizar.');
                        }

                        $shipment = $this->labels()->generate($record, $quote, (int) $data['option'], $data, Filament::auth()->user());
                    } catch (InvalidArgumentException|EnviaException $e) {
                        Notification::make()->title('No se generó la guía')->body($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    match ($shipment->status) {
                        EnviaShipment::GENERATED => Notification::make()->title('Guía generada')
                            ->body("Número de guía: {$shipment->tracking_number}.")->success()->send(),
                        EnviaShipment::FAILED => Notification::make()->title('Envia no generó la guía')
                            ->body($shipment->error_message)->danger()->persistent()->send(),
                        default => Notification::make()->title('Guía sin confirmar')
                            ->body('Envia no respondió con claridad: la guía pudo crearse y cobrarse. No se reintentó. Usa "Verificar intento de guía" antes de intentar otra.')
                            ->warning()->persistent()->send(),
                    };

                    $livewire->redirect(ManageOrder::getUrl(['record' => $record]));
                }),

            Action::make('envia_verify')
                ->label('Revisar si la guía se compró')
                ->icon('heroicon-o-magnifying-glass')
                ->color('warning')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->labels()->activeShipment($record)?->needsVerification())
                ->modalHeading('Verificar intento de guía')
                ->modalDescription('Envia no confirmó si creó la guía. Se buscan en Envia los envíos de esas fechas; indica si alguno es esta guía. No se compra ni se cancela nada.')
                ->modalWidth('4xl')
                ->modalSubmitActionLabel('Guardar verificación')
                ->mountUsing(function (Forms\Form $form, Order $record) {
                    // Una búsqueda en Envia por cada vez que se abre.
                    $this->labels()->verify($this->labels()->activeShipment($record), Filament::auth()->user());
                    $form->fill();
                })
                ->modalSubmitAction(fn (StaticAction $action, Order $record) => $action->visible(
                    blank($this->labels()->activeShipment($record)?->verification['error'] ?? null)
                ))
                ->form(function (Order $record) {
                    $shipment = $this->labels()->activeShipment($record);
                    $verification = $shipment?->verification ?? [];

                    $summary = Forms\Components\Placeholder::make('attempt')
                        ->label('Intento')
                        ->content(sprintf(
                            '%s · %s %s · $%s · %s · autorizó %s',
                            $shipment?->requested_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
                            $shipment?->option['carrierDescription'] ?? $shipment?->carrier,
                            $shipment?->option['serviceDescription'] ?? $shipment?->service,
                            number_format((float) $shipment?->quoted_price, 2),
                            $shipment?->error_message ?: 'proceso interrumpido',
                            $shipment?->staff ? trim($shipment->staff->first_name.' '.$shipment->staff->last_name) : '—',
                        ));

                    if (filled($verification['error'] ?? null)) {
                        return [
                            $summary,
                            Forms\Components\Placeholder::make('error')
                                ->label('No se pudo buscar en Envia')
                                ->content($verification['error'].' Cierra y vuelve a abrir para reintentar la búsqueda.'),
                        ];
                    }

                    $options = collect($verification['candidates'] ?? [])->mapWithKeys(fn (array $c) => [$c['id'] => trim(sprintf(
                        'Guía %s · %s · %s · %s%s%s',
                        $c['tracking_number'] ?: 'sin número',
                        $c['service'] ?: '¿servicio?',
                        $c['status'] ?: '¿estado?',
                        $c['created_at'] ?: '¿fecha?',
                        $c['total'] !== null ? ' · $'.number_format($c['total'], 2) : '',
                        ($c['consignee'] ? ' · '.implode(', ', $c['consignee']) : '')
                            .($c['matches_reference'] ? ' · ✓ referencia del pedido' : ''),
                    ))])->all();

                    return [
                        $summary,
                        Forms\Components\Radio::make('result')
                            ->label(count($options) ? 'Envíos encontrados en Envia' : 'No se encontraron envíos en esas fechas')
                            ->options($options + ['none' => 'Ninguno es esta guía: no se creó (permitir un nuevo intento)'])
                            ->required(),
                        Forms\Components\Checkbox::make('checked_panel')
                            ->label('También revisé el panel de Envia (Envíos).')
                            ->accepted()
                            ->validationMessages(['accepted' => 'Revisa también el panel de Envia.']),
                    ];
                })
                ->action(function (Order $record, array $data, ManageOrder $livewire, Action $action) {
                    $shipment = $this->labels()->activeShipment($record);

                    try {
                        $data['result'] === 'none'
                            ? $this->labels()->confirmNotCreated($shipment, Filament::auth()->user())
                            : $this->labels()->confirmCreated($shipment, (string) $data['result'], Filament::auth()->user());
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->title('No se guardó la verificación')->body($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()->title('Verificación guardada')->success()->send();
                    $livewire->redirect(ManageOrder::getUrl(['record' => $record]));
                }),

            Action::make('envia_label_pdf')
                ->label('Imprimir etiqueta')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->labels()->activeShipment($record)?->hasLabel())
                ->url(fn (Order $record) => route('admin.envia.label', $this->labels()->activeShipment($record)))
                ->openUrlInNewTab(),

            Action::make('envia_preparation')
                ->label(fn (Order $record) => $this->preparation($record) ? 'Cómo se eligió la paquetería' : 'Preparar envío')
                ->icon('heroicon-o-cpu-chip')
                ->color(fn (Order $record) => $this->preparation($record)?->statusColor() ?? 'gray')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && $this->canQuote($record)
                    && ($this->preparation($record) || in_array($record->status, ShipmentPreparer::PAID_STATUSES, true)))
                ->modalHeading('Preparación automática del envío')
                ->modalDescription('Caja, peso, cotización y paquetería elegida según el criterio de Tienda en línea → Envia. No compra guías.')
                ->modalWidth('5xl')
                ->modalContent(fn (Order $record) => view('filament.envia.preparation', [
                    'preparation' => $this->preparation($record),
                    'strategies' => EnviaSetting::STRATEGIES,
                    'links' => ($p = $this->preparation($record)) && $p->review_reasons
                        ? app(ShippingFixLinks::class)->forOrder($record, $p->review_reasons)
                        : [],
                ]))
                ->modalSubmitActionLabel(fn (Order $record) => $this->preparation($record) ? 'Volver a preparar' : 'Preparar ahora')
                ->modalSubmitAction(fn (StaticAction $action, Order $record) => $action->visible(! $this->labels()->activeShipment($record)))
                ->action(function (Order $record, ManageOrder $livewire, Action $action) {
                    try {
                        $preparation = app(ShipmentPreparer::class)->prepare($record, force: true, staff: Filament::auth()->user());
                    } catch (EnviaException $e) {
                        Notification::make()->title('No se pudo preparar')->body($e->getMessage())->danger()->send();
                        $action->halt();
                    }

                    Notification::make()
                        ->title('Preparación: '.$preparation->statusLabel())
                        ->body(implode("\n", $preparation->review_reasons ?? []) ?: null)
                        ->color($preparation->statusColor())
                        ->send();

                    $livewire->redirect(ManageOrder::getUrl(['record' => $record]));
                }),

            Action::make('envia_shipments')
                ->label('Historial de guías y rastreo')
                ->icon('heroicon-o-clipboard-document-list')
                ->color('gray')
                ->visible(fn (Order $record) => $this->staffCanManageOrders() && EnviaShipment::query()->where('order_id', $record->id)->exists())
                ->modalHeading('Guías de envío del pedido')
                ->modalWidth('5xl')
                ->modalContent(fn (Order $record) => view('filament.envia.shipments', [
                    'shipments' => EnviaShipment::query()->where('order_id', $record->id)->with(['staff', 'trackingEvents'])->latest('id')->get(),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar'),

        ];

        // A la vista lo de todos los días (comprar guía, imprimir, revisar un
        // intento); lo de consulta o a mano, en el menú "Más de envío".
        $grouped = ['envia_preparation', 'envia_quote', 'envia_quote_results', 'envia_shipments'];
        $main = array_filter($all, fn (Action $action) => ! in_array($action->getName(), $grouped, true));
        $more = array_values(array_filter($all, fn (Action $action) => in_array($action->getName(), $grouped, true)));

        return [
            ...$main,
            ActionGroup::make($more)
                ->label('Más de envío')
                ->icon('heroicon-m-chevron-down')
                ->iconPosition('after')
                ->color('gray')
                ->button(),
            ...$actions,
        ];
    }

    private function run(ManageOrder $livewire, Order $record, callable $change, callable $message): void
    {
        try {
            $cents = $change();
        } catch (InvalidArgumentException $e) {
            Notification::make()->title('No se pudo cambiar el envío')->body($e->getMessage())->danger()->send();

            return;
        }

        [$title, $body] = $message($cents);
        Notification::make()->title($title)->body($body)->success()->send();

        // Recarga la página para mostrar los totales nuevos.
        $livewire->redirect(ManageOrder::getUrl(['record' => $record]));
    }

    /**
     * Se cotiza en pedidos no cancelados con dirección de envío.
     */
    private function canQuote(Order $order): bool
    {
        return $order->status !== 'cancelled' && $order->shippingAddress !== null;
    }

    /**
     * Opciones de una cotización con las que se puede comprar guía (sin las
     * que Envia solo cotiza ni las que exigen sucursal de origen). Conserva
     * el índice original.
     *
     * @return array<int, array>
     */
    private function buyableOptions(EnviaQuote $quote): array
    {
        $settings = EnviaSetting::current();

        return array_filter($quote->options ?? [], fn (array $option) => ! $settings->isQuoteOnly($option['carrier'], $option['service'])
            && $settings->branchPickupBlocker($option) === null);
    }

    /**
     * Desglose del paquete para el formulario de cotización: peso de
     * productos + caja vacía, medidas y C.P. El peso volumétrico lo calcula
     * Envia con el divisor de cada servicio y se ve en la comparativa.
     */
    private function packageSummaryHtml(Order $order, mixed $boxId): HtmlString
    {
        $weights = app(OrderPackageWeight::class)->forOrder($order);
        $box = $boxId ? ShippingBox::query()->find($boxId) : null;
        $kg = fn (float $value) => (rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') ?: '0').' kg';
        $origin = EnviaSetting::current()->sender_postcode ?: ShippingSetting::current()->origin_postcode;

        $lines = [
            'Productos: '.$kg($weights['kg']).($weights['missing'] || $weights['invalid'] ? ' (incluye peso por omisión)' : '')
                .($weights['estimated'] ? ' (incluye pesos estimados)' : ''),
            $box ? 'Caja vacía: '.$kg($box->weight_kg) : 'Caja: elige una',
            $box ? '<strong>Total: '.$kg($weights['kg'] + $box->weight_kg).'</strong>' : null,
            $box ? 'Medidas: '.(float) $box->length_cm.' × '.(float) $box->width_cm.' × '.(float) $box->height_cm.' cm' : null,
            'C.P. '.e($origin).' → '.e((string) $order->shippingAddress?->postcode),
        ];

        return new HtmlString(collect($lines)->filter()->map(fn ($line) => '<div>'.$line.'</div>')->implode('')
            .'<div style="margin-top:.35rem;opacity:.7;font-size:.85em">Envia calcula el peso volumétrico con el factor de cada servicio; en la comparativa se ve el peso que cobra cada uno.</div>');
    }

    private function suggestedWeight(Order $order, ShippingBox $box): float
    {
        return round(app(OrderPackageWeight::class)->forOrder($order)['kg'] + $box->weight_kg, 3);
    }

    private function productsWeightHtml(Order $order): HtmlString
    {
        $weights = app(OrderPackageWeight::class);
        $weight = $weights->forOrder($order);
        $html = e(rtrim(rtrim(number_format($weight['kg'], 3, '.', ''), '0'), '.') ?: '0').' kg';

        if ($warning = $weights->warning($weight)) {
            $html .= '<div style="margin-top:.35rem;color:#b45309">⚠ '.e($warning).'</div>'
                .$this->fixLinksHtml($order, [$warning]);
        }

        return new HtmlString($html);
    }

    /**
     * Botones a la página donde se corrige cada aviso (ShippingFixLinks).
     */
    private function fixLinksHtml(Order $order, array $messages = [], ?EnviaQuote $quote = null): string
    {
        return view('filament.envia.fix-links', [
            'links' => app(ShippingFixLinks::class)->forOrder($order, $messages, $quote),
        ])->render();
    }

    /**
     * Opción preseleccionada al generar la guía: la que eligió la
     * preparación automática si es de esta misma cotización; si no, la
     * primera que se puede comprar.
     */
    private function defaultOption(Order $order, EnviaQuote $quote): ?int
    {
        $buyable = $this->buyableOptions($quote);
        $preparation = $this->preparation($order);

        if ($preparation?->status === EnviaPreparation::READY && $preparation->envia_quote_id === $quote->id
            && array_key_exists((int) $preparation->selected_index, $buyable)) {
            return (int) $preparation->selected_index;
        }

        return array_key_first($buyable);
    }

    private function preparation(Order $order): ?EnviaPreparation
    {
        return EnviaPreparation::query()->where('order_id', $order->id)->first();
    }

    private function labels(): EnviaLabelService
    {
        return app(EnviaLabelService::class);
    }

    /**
     * Recuadro "Guía de envío" en la columna derecha del pedido.
     */
    public function extendInfolistAsideSchema(array $schema): array
    {
        $shipment = fn (Order $record) => EnviaShipment::query()->where('order_id', $record->id)->latest('id')->first();

        $prep = fn (Order $record) => $this->preparation($record);

        // Bloque principal: qué sigue, qué falta y los pasos, en lenguaje simple.
        $overview = Infolists\Components\Section::make('Envío')
            ->compact()
            ->visible(fn (Order $record) => $this->staffCanManageOrders() && ($record->shippingAddress !== null || $shipment($record) !== null))
            ->schema([
                Infolists\Components\ViewEntry::make('envia_overview')
                    ->hiddenLabel()
                    ->view('filament.envia.order-overview')
                    ->state(fn (Order $record) => app(OrderShippingOverview::class)->forOrder($record, $prep($record), $shipment($record))),
            ]);

        // Detalle de la guía para consulta (cerrado por omisión).
        $section = Infolists\Components\Section::make('Guía de envío')
            ->compact()
            ->collapsible()
            ->collapsed()
            ->visible(fn (Order $record) => $shipment($record) !== null)
            ->schema([
                Infolists\Components\TextEntry::make('envia_status')
                    ->hiddenLabel()
                    ->badge()
                    ->state(fn (Order $record) => $shipment($record)?->statusLabel()
                        .($shipment($record)?->sandbox ? ' · pruebas' : ''))
                    ->color(fn (Order $record) => $shipment($record)?->statusColor() ?? 'gray'),
                Infolists\Components\TextEntry::make('envia_tracking')
                    ->label('Número de guía')
                    ->state(fn (Order $record) => $shipment($record)?->tracking_number)
                    ->placeholder('—')
                    ->copyable(),
                Infolists\Components\TextEntry::make('envia_handoff')
                    ->label('Entrega a la paquetería')
                    ->visible(fn (Order $record) => (bool) $shipment($record)?->isGenerated())
                    ->state(fn (Order $record) => $shipment($record)?->handoffInstructions())
                    ->color(fn (Order $record) => $shipment($record)?->origin_branch ? 'warning' : null),
                Infolists\Components\TextEntry::make('envia_tracking_status')
                    ->label('Rastreo')
                    ->badge()
                    ->visible(fn (Order $record) => (bool) $shipment($record)?->isGenerated())
                    ->state(fn (Order $record) => TrackingStatus::label($shipment($record)?->tracking_status))
                    ->color(fn (Order $record) => TrackingStatus::color($shipment($record)?->tracking_status)),
                Infolists\Components\TextEntry::make('envia_tracking_review')
                    ->hiddenLabel()
                    ->state(fn (Order $record) => $shipment($record)?->tracking_review)
                    ->visible(fn (Order $record) => filled($shipment($record)?->tracking_review))
                    ->color('warning'),
                Infolists\Components\TextEntry::make('envia_customer_notices')
                    ->label('Avisos al cliente')
                    ->visible(fn (Order $record) => (bool) $shipment($record)?->isGenerated())
                    ->state(fn (Order $record) => $shipment($record)?->customerNoticesSummary()),
                Infolists\Components\TextEntry::make('envia_service')
                    ->label('Paquetería')
                    ->state(fn (Order $record) => ($s = $shipment($record))
                        ? ($s->option['carrierDescription'] ?? $s->carrier).' · '.($s->option['serviceDescription'] ?? $s->service)
                            .' · $'.number_format($s->total_price ?? $s->quoted_price, 2)
                        : null),
                Infolists\Components\TextEntry::make('envia_error')
                    ->hiddenLabel()
                    ->state(fn (Order $record) => $shipment($record)?->error_message)
                    ->visible(fn (Order $record) => filled($shipment($record)?->error_message))
                    ->color('danger'),
                Infolists\Components\TextEntry::make('envia_label')
                    ->hiddenLabel()
                    ->state('Ver / imprimir etiqueta')
                    ->visible(fn (Order $record) => (bool) $shipment($record)?->hasLabel())
                    ->url(fn (Order $record) => $shipment($record)?->hasLabel() ? route('admin.envia.label', $shipment($record)) : null, shouldOpenInNewTab: true)
                    ->color('primary'),
            ]);

        array_splice($schema, min(2, count($schema)), 0, [$overview, $section]);

        return $schema;
    }

    private function service(): FreeShippingService
    {
        return app(FreeShippingService::class);
    }

    private function staffCanManageOrders(): bool
    {
        $staff = Filament::auth()->user();

        return $staff && ($staff->admin || $staff->checkPermissionTo('sales:manage-orders', 'staff'));
    }
}
