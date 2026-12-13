@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\Shipping\EnviaQuote> $quotes */
    $money = fn ($value) => '$'.number_format((float) $value, 2);
    $kg = fn ($value) => (rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.') ?: '0').' kg';
    $cell = 'padding:.5rem .75rem;border-bottom:1px solid rgba(127,127,127,.2);text-align:left;vertical-align:top';
    $num = $cell.';text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums';
@endphp

<div style="display:flex;flex-direction:column;gap:1rem">
    @foreach ($quotes as $quote)
        <details @if ($loop->first) open @endif style="border:1px solid rgba(127,127,127,.25);border-radius:.75rem;padding:.75rem 1rem">
            <summary style="cursor:pointer;display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
                <strong>{{ $quote->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</strong>
                <span style="opacity:.75">{{ ($quote->boxIsSimulated() ? 'SIMULADA · ' : '').($quote->box['name'] ?? 'Caja') }} · {{ $quote->box['length_cm'] ?? '?' }} × {{ $quote->box['width_cm'] ?? '?' }} × {{ $quote->box['height_cm'] ?? '?' }} cm · {{ $kg($quote->weight_kg) }}</span>
                <span style="opacity:.75">{{ $quote->origin['postcode'] ?? '' }} → {{ $quote->destination['postcode'] ?? '' }} {{ $quote->destination['city'] ?? '' }}, {{ $quote->destination['state'] ?? '' }}</span>
                @if ($quote->cheapest_price !== null)
                    <span>Desde <strong>{{ $money($quote->cheapest_price) }}</strong></span>
                @endif
                @if ($quote->sandbox)
                    <x-filament::badge color="warning">Pruebas (precios no reales)</x-filament::badge>
                @endif
                @if ($quote->boxIsSimulated())
                    <x-filament::badge color="danger">Caja SIMULADA</x-filament::badge>
                @endif
                @if ($quote->data_trust)
                    <x-filament::badge :color="\App\Services\Shipping\Envia\PackageTrust::color($quote->data_trust)">{{ \App\Services\Shipping\Envia\PackageTrust::label($quote->data_trust) }}</x-filament::badge>
                @endif
                @if ($quote->staff)
                    <span style="opacity:.6;font-size:.85em">por {{ trim($quote->staff->first_name.' '.$quote->staff->last_name) }}</span>
                @endif
            </summary>

            <div style="margin-top:.75rem;display:flex;flex-direction:column;gap:.75rem">
                @foreach ($quote->warnings ?? [] as $warning)
                    <div style="padding:.5rem .75rem;border-radius:.5rem;background:rgba(245,158,11,.12);color:#b45309">⚠ {{ $warning }}</div>
                @endforeach
                @if ($loop->first)
                    @include('filament.envia.fix-links', ['links' => $links ?? []])
                @endif

                @if (($quote->destination['captured_city'] ?? '') !== '' && mb_strtolower($quote->destination['captured_city']) !== mb_strtolower($quote->destination['city'] ?? ''))
                    <div style="font-size:.875rem;opacity:.75">
                        La dirección del pedido dice «{{ $quote->destination['captured_city'] }}»; según el C.P. es {{ $quote->destination['city'] }}. Se cotizó con el dato del C.P.
                    </div>
                @endif

                @php($cheapest = collect($quote->options ?? [])->reject(fn ($o) => $o['quoteOnly'] ?? false)->sortBy('totalPrice')->first())
                @if ($cheapest)
                    @php($cheapMargin = $quote->margin($cheapest))
                    <div style="padding:.6rem .85rem;border-radius:.5rem;background:rgba(127,127,127,.08);font-size:.9rem">
                        La más barata es <strong>{{ $cheapest['carrierDescription'] }} · {{ $cheapest['serviceDescription'] }}</strong>
                        por <strong>{{ $money($quote->realCost($cheapest)) }}</strong>@if ($cheapest['deliveryEstimate'] ?? null) ({{ $cheapest['deliveryEstimate'] }})@endif.
                        El cliente pagó {{ $money($quote->customer_paid) }} de envío:
                        <strong style="color:{{ $cheapMargin >= 0 ? '#16a34a' : '#dc2626' }}">
                            {{ $cheapMargin >= 0 ? 'sobran '.$money($cheapMargin) : 'la tienda pone '.$money(abs($cheapMargin)) }}
                        </strong>.
                    </div>
                @endif

                @php($productsKg = (float) ($quote->products_weight_kg ?? 0))
                @php($boxKg = (float) ($quote->box['weight_kg'] ?? 0))
                <div style="display:flex;flex-wrap:wrap;gap:.25rem 1.25rem;font-size:.8125rem;opacity:.85">
                    <span><span style="opacity:.6">Productos</span> {{ $kg($productsKg) }}</span>
                    <span><span style="opacity:.6">Caja vacía</span> {{ $kg($boxKg) }}</span>
                    <span><span style="opacity:.6">Calculado</span> {{ $kg($productsKg + $boxKg) }}</span>
                    <span><span style="opacity:.6">Cotizado</span> <strong>{{ $kg($quote->weight_kg) }}</strong></span>
                    <span><span style="opacity:.6">Medidas</span> {{ $quote->box['length_cm'] ?? '?' }} × {{ $quote->box['width_cm'] ?? '?' }} × {{ $quote->box['height_cm'] ?? '?' }} cm</span>
                    <span><span style="opacity:.6">Origen</span> {{ $quote->origin['postcode'] ?? '' }} {{ $quote->origin['city'] ?? '' }}, {{ $quote->origin['state'] ?? '' }}</span>
                </div>

                @if ($quote->options)
                    <div style="overflow-x:auto">
                        <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                            <thead>
                                <tr style="opacity:.7">
                                    <th style="{{ $cell }}">Paquetería</th>
                                    <th style="{{ $cell }}">Servicio</th>
                                    <th style="{{ $cell }}">Tiempo estimado</th>
                                    <th style="{{ $num }}">Peso cobrado</th>
                                    <th style="{{ $num }}">Precio Envia</th>
                                    <th style="{{ $num }}">Manejo</th>
                                    <th style="{{ $num }}">Costo total</th>
                                    <th style="{{ $num }}">Cliente pagó</th>
                                    <th style="{{ $num }}">Ganas / pierdes</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($quote->options as $option)
                                    @php($margin = $quote->margin($option))
                                    <tr>
                                        <td style="{{ $cell }}"><strong>{{ $option['carrierDescription'] }}</strong></td>
                                        <td style="{{ $cell }}">
                                            {{ $option['serviceDescription'] }}
                                            @if ($option['dropOff'] ?? null)
                                                <div style="opacity:.6;font-size:.85em">{{ $option['dropOff'] }}</div>
                                            @endif
                                            @if ($option['quoteOnly'] ?? false)
                                                <x-filament::badge color="gray" size="sm">Solo cotiza (sin guía)</x-filament::badge>
                                            @endif
                                            @if ($branchBlocker = \App\Models\Shipping\EnviaSetting::current()->branchPickupBlocker($option))
                                                <x-filament::badge color="warning" size="sm" :tooltip="$branchBlocker">Requiere sucursal de origen</x-filament::badge>
                                            @endif
                                        </td>
                                        <td style="{{ $cell }}">
                                            {{ $option['deliveryEstimate'] ?: '—' }}
                                            @if ($option['deliveryDate'])
                                                <div style="opacity:.6;font-size:.85em">aprox. {{ $option['deliveryDate'] }}</div>
                                            @endif
                                        </td>
                                        <td style="{{ $num }}">
                                            @if (($option['billedWeight'] ?? null) !== null)
                                                {{ $kg($option['billedWeight']) }}
                                                @if (($option['billedWeightType'] ?? null) === 'volumetric')
                                                    <div style="opacity:.6;font-size:.85em">volumétrico</div>
                                                @endif
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td style="{{ $num }}">{{ $money($option['totalPrice']) }} {{ $option['currency'] !== 'MXN' ? $option['currency'] : '' }}</td>
                                        <td style="{{ $num }}">{{ $money($quote->handling_cost) }}</td>
                                        <td style="{{ $num }};font-weight:600">{{ $money($quote->realCost($option)) }}</td>
                                        <td style="{{ $num }}">{{ $money($quote->customer_paid) }}</td>
                                        <td style="{{ $num }};font-weight:600;color:{{ $margin >= 0 ? '#16a34a' : '#dc2626' }}">
                                            {{ $margin >= 0 ? '+' : '−' }}{{ $money(abs($margin)) }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div style="font-size:.8rem;opacity:.6">
                        "Ganas / pierdes" = lo que pagó el cliente de envío − costo total (precio de Envia + manejo). En rojo: la tienda pone la diferencia.
                        Para comprar una, usa "Comprar guía".
                    </div>
                @else
                    <div style="opacity:.75">Ninguna paquetería devolvió precio para este paquete.</div>
                @endif

                @if ($quote->carrier_errors)
                    <div style="font-size:.875rem">
                        <div style="font-weight:600;margin-bottom:.25rem">Sin precio</div>
                        <ul style="margin:0;padding-left:1.25rem;list-style:disc">
                            @foreach ($quote->carrier_errors as $carrier => $error)
                                <li><strong>{{ $carrier }}</strong>: {{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </details>
    @endforeach
</div>
