@php
    /** @var \App\Models\Shipping\EnviaPreparation|null $preparation */
    $money = fn ($value) => '$'.number_format((float) $value, 2);
    $kg = fn ($value) => (rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.') ?: '0').' kg';
    $cell = 'padding:.4rem .6rem;border-bottom:1px solid rgba(127,127,127,.2);text-align:left;vertical-align:top';
    $decision = $preparation?->decision ?? [];
@endphp

@if (! $preparation)
    <div style="opacity:.75">Este pedido todavía no se ha preparado. "Preparar ahora" elige la caja, cotiza y escoge la paquetería. <strong>No compra la guía</strong>: eso se hace después con "Comprar guía".</div>
@else
    <div style="display:flex;flex-direction:column;gap:1rem;font-size:.875rem">
        <div style="display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
            <x-filament::badge :color="$preparation->statusColor()">{{ $preparation->statusLabel() }}</x-filament::badge>
            @if ($preparation->data_trust)
                <x-filament::badge :color="\App\Services\Shipping\Envia\PackageTrust::color($preparation->data_trust)">{{ \App\Services\Shipping\Envia\PackageTrust::label($preparation->data_trust) }}</x-filament::badge>
            @endif
            <span style="opacity:.6">Actualizada el {{ $preparation->updated_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</span>
        </div>

        @if ($option = $preparation->selected_option)
            <div style="padding:.85rem 1rem;border-radius:.75rem;border:1px solid rgba(22,163,74,.45);background:rgba(22,163,74,.06)">
                <div style="font-size:.75rem;opacity:.65">Paquetería elegida</div>
                <div style="font-size:1.05rem;font-weight:700;margin-top:.1rem">{{ $option['carrierDescription'] }} · {{ $option['serviceDescription'] }}</div>
                <div style="margin-top:.2rem">
                    <strong>{{ $money($option['totalPrice']) }} {{ $option['currency'] }}</strong>
                    @if ($option['deliveryEstimate'] ?? null) · tarda {{ $option['deliveryEstimate'] }} @endif
                    @isset($decision['box']) · caja {{ $decision['box'] }} @endisset
                    @isset($decision['package_kg']) · {{ $kg($decision['package_kg']) }} @endisset
                </div>
                @if ($preparation->strategy)
                    <div style="margin-top:.2rem;opacity:.65">Se eligió por: {{ $strategies[$preparation->strategy] ?? $preparation->strategy }}</div>
                @endif
            </div>
        @endif

        @if ($preparation->review_reasons)
            <div style="padding:.6rem .85rem;border-radius:.5rem;background:rgba(245,158,11,.12);color:#b45309">
                <strong>Qué falta antes de comprar la guía:</strong>
                <ul style="margin:.25rem 0 0;padding-left:1.25rem;list-style:disc">
                    @foreach ($preparation->review_reasons as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
                @include('filament.envia.fix-links', ['links' => $links ?? []])
                <div style="margin-top:.4rem;color:inherit;opacity:.85">Cuando lo corrijas, pulsa "Volver a preparar".</div>
            </div>
        @endif

        @if ($preparation->error_message)
            <div style="padding:.5rem .75rem;border-radius:.5rem;background:rgba(220,38,38,.1);color:#b91c1c">{{ $preparation->error_message }}</div>
        @endif

        <details style="border:1px solid rgba(127,127,127,.25);border-radius:.75rem;padding:.6rem .9rem">
            <summary style="cursor:pointer;font-weight:600">Ver detalles: cajas, pesos y todas las paqueterías comparadas</summary>
            <div style="display:flex;flex-direction:column;gap:1rem;margin-top:.75rem">
        <div style="display:flex;flex-wrap:wrap;gap:.25rem 1.25rem">
            @isset($decision['products_kg'])<span><span style="opacity:.6">Productos</span> {{ $kg($decision['products_kg']) }}</span>@endisset
            @isset($decision['box'])<span><span style="opacity:.6">Caja</span> {{ $decision['box'] }}</span>@endisset
            @isset($decision['package_kg'])<span><span style="opacity:.6">Paquete</span> {{ $kg($decision['package_kg']) }}</span>@endisset
            @if ($preparation->envia_quote_id)<span><span style="opacity:.6">Cotización</span> #{{ $preparation->envia_quote_id }}</span>@endif
            <span><span style="opacity:.6">Veces preparado</span> {{ $preparation->runs }}</span>
        </div>

        @if (($decision['missing_weights'] ?? []) || ($decision['invalid_weights'] ?? []) || ($decision['estimated_weights'] ?? []))
            <div>
                <div style="font-weight:600;margin-bottom:.25rem">Pesos de los productos</div>
                <ul style="margin:0;padding-left:1.25rem;list-style:disc">
                    @foreach ($decision['missing_weights'] ?? [] as $item)
                        <li>{{ $item['name'] }} — sin peso capturado</li>
                    @endforeach
                    @foreach ($decision['invalid_weights'] ?? [] as $item)
                        <li style="color:#b91c1c">{{ $item['name'] }}@if ($item['sku'] ?? null) ({{ $item['sku'] }})@endif — {{ $item['reason'] }}</li>
                    @endforeach
                    @foreach ($decision['estimated_weights'] ?? [] as $item)
                        <li style="color:#b45309">{{ $item['name'] }}@if ($item['sku'] ?? null) ({{ $item['sku'] }})@endif — peso {{ \App\Services\Shipping\ProductWeightCatalog::label($item['status']) }}, no verificado</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($decision['boxes'] ?? [])
            <div>
                <div style="font-weight:600;margin-bottom:.25rem">Cajas evaluadas</div>
                <ul style="margin:0;padding-left:1.25rem;list-style:disc">
                    @foreach ($decision['boxes'] as $box)
                        <li>{{ $box['box'] }} — {{ $box['fits'] ? 'sirve' : 'no sirve: '.$box['why'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (($decision['candidates'] ?? []) || ($decision['excluded'] ?? []))
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse">
                    <thead>
                        <tr style="opacity:.7">
                            <th style="{{ $cell }}">#</th>
                            <th style="{{ $cell }}">Paquetería · servicio</th>
                            <th style="{{ $cell }}">Precio</th>
                            <th style="{{ $cell }}">Días</th>
                            <th style="{{ $cell }}">Puntuación</th>
                            <th style="{{ $cell }}">Resultado</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($decision['candidates'] ?? [] as $position => $c)
                            <tr>
                                <td style="{{ $cell }}">{{ $position + 1 }}</td>
                                <td style="{{ $cell }}">{{ $c['carrier'] }} · {{ $c['service'] }}@if ($c['branch'] ?? null) <div style="opacity:.7;font-size:.85em">Llevar a sucursal {{ $c['branch'] }}</div>@endif</td>
                                <td style="{{ $cell }}">{{ $money($c['price']) }}</td>
                                <td style="{{ $cell }}">{{ $c['days'] ?? '—' }}</td>
                                <td style="{{ $cell }}">{{ $c['score'] }}</td>
                                <td style="{{ $cell }};{{ $position === 0 ? 'color:#16a34a;font-weight:600' : '' }}">{{ $position === 0 ? 'Elegida' : 'Candidata' }}</td>
                            </tr>
                        @endforeach
                        @foreach ($decision['excluded'] ?? [] as $c)
                            <tr style="opacity:.65">
                                <td style="{{ $cell }}">—</td>
                                <td style="{{ $cell }}">{{ $c['carrier'] }} · {{ $c['service'] }}</td>
                                <td style="{{ $cell }}">{{ $money($c['price']) }}</td>
                                <td style="{{ $cell }}">{{ $c['days'] ?? '—' }}</td>
                                <td style="{{ $cell }}">—</td>
                                <td style="{{ $cell }}">Descartada: {{ $c['why'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($decision['carrier_errors'] ?? [])
            <div>
                <div style="font-weight:600;margin-bottom:.25rem">Paqueterías sin precio</div>
                <ul style="margin:0;padding-left:1.25rem;list-style:disc">
                    @foreach ($decision['carrier_errors'] as $carrier => $error)
                        <li><strong>{{ $carrier }}</strong>: {{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
            </div>
        </details>
    </div>
@endif
