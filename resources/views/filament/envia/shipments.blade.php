@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\Shipping\EnviaShipment> $shipments */
    $money = fn ($value) => $value === null ? '—' : '$'.number_format((float) $value, 2);
    $tz = config('app.timezone');
@endphp

<div style="display:flex;flex-direction:column;gap:1rem">
    @foreach ($shipments as $shipment)
        <details @if ($loop->first) open @endif style="border:1px solid rgba(127,127,127,.25);border-radius:.75rem;padding:.75rem 1rem">
            <summary style="cursor:pointer;display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center">
                <x-filament::badge :color="$shipment->statusColor()">{{ $shipment->statusLabel() }}</x-filament::badge>
                <strong>{{ $shipment->option['carrierDescription'] ?? $shipment->carrier }} · {{ $shipment->option['serviceDescription'] ?? $shipment->service }}</strong>
                @if ($shipment->tracking_number)
                    <span>Guía <strong style="font-family:monospace">{{ $shipment->tracking_number }}</strong></span>
                @endif
                <span style="opacity:.75">{{ $shipment->requested_at?->timezone($tz)->format('d/m/Y H:i') }}</span>
                @if ($shipment->sandbox)
                    <x-filament::badge color="warning">Pruebas</x-filament::badge>
                @endif
            </summary>

            <div style="margin-top:.75rem;display:grid;grid-template-columns:repeat(auto-fit,minmax(12rem,1fr));gap:.5rem 1.5rem;font-size:.875rem">
                <div><div style="opacity:.6">Autorizó</div>{{ $shipment->staff ? trim($shipment->staff->first_name.' '.$shipment->staff->last_name) : '—' }}</div>
                <div><div style="opacity:.6">Precio cotizado</div>{{ $money($shipment->quoted_price) }} {{ $shipment->currency }}</div>
                <div><div style="opacity:.6">Cobrado por Envia</div>{{ $money($shipment->total_price) }}</div>
                <div><div style="opacity:.6">Saldo después</div>{{ $money($shipment->current_balance) }}</div>
                <div><div style="opacity:.6">Paquete</div>{{ $shipment->box['name'] ?? 'Caja' }} · {{ rtrim(rtrim(number_format($shipment->weight_kg, 3, '.', ''), '0'), '.') }} kg</div>
                <div><div style="opacity:.6">Destino</div>{{ $shipment->destination['name'] ?? '' }}, C.P. {{ $shipment->destination['postalCode'] ?? '' }} {{ $shipment->destination['city'] ?? '' }}</div>
                <div><div style="opacity:.6">Referencia</div>{{ $shipment->order_reference ?: '—' }}</div>
                @if ($shipment->hasLabel())
                    <div>
                        <div style="opacity:.6">Etiqueta</div>
                        <a href="{{ route('admin.envia.label', $shipment) }}" target="_blank" rel="noopener" style="text-decoration:underline">Ver</a>
                        ·
                        <a href="{{ route('admin.envia.label', ['shipment' => $shipment, 'descargar' => 1]) }}" style="text-decoration:underline">Descargar PDF</a>
                    </div>
                @endif
                @if ($shipment->track_url && str_starts_with($shipment->track_url, 'https://'))
                    <div><div style="opacity:.6">Rastreo</div><a href="{{ $shipment->track_url }}" target="_blank" rel="noopener noreferrer" style="text-decoration:underline">Abrir en Envia</a></div>
                @endif
            </div>

            @if ($shipment->error_message)
                <div style="margin-top:.75rem;padding:.5rem .75rem;border-radius:.5rem;background:rgba(220,38,38,.1);color:#b91c1c;font-size:.875rem">
                    {{ $shipment->error_message }}@if ($shipment->error_code) (código {{ $shipment->error_code }})@endif
                </div>
            @endif

            @if ($shipment->events)
                <div style="margin-top:.75rem;font-size:.8125rem">
                    <div style="font-weight:600;margin-bottom:.25rem">Operaciones</div>
                    <ol style="margin:0;padding-left:1.25rem;list-style:decimal;display:flex;flex-direction:column;gap:.15rem">
                        @foreach ($shipment->events as $event)
                            <li>
                                <span style="opacity:.6">{{ \Illuminate\Support\Carbon::parse($event['at'])->timezone($tz)->format('d/m/Y H:i:s') }}</span>
                                {{ $event['message'] }}
                                @if ($event['staff']) <span style="opacity:.6">— {{ $event['staff'] }}</span> @endif
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif
        </details>
    @endforeach
</div>
