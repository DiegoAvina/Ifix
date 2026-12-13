@php
    $money = fn (?float $value) => $value === null ? '—' : ($value < 0 ? '−' : '').'$'.number_format(abs($value), 2);
    $card = 'rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10';
@endphp
<x-filament-widgets::widget>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:.75rem">
        <div class="{{ $card }}">
            <div class="text-sm text-gray-500 dark:text-gray-400">Guías generadas</div>
            <div class="mt-1 text-2xl font-semibold">{{ $summary['count'] }}</div>
        </div>
        <div class="{{ $card }}">
            <div class="text-sm text-gray-500 dark:text-gray-400">Gasto en Envia</div>
            <div class="mt-1 text-2xl font-semibold">{{ $money($summary['envia']) }}</div>
            @if ($summary['handling'] > 0)
                <div class="text-xs text-gray-500">+ {{ $money($summary['handling']) }} de manejo</div>
            @endif
        </div>
        <div class="{{ $card }}">
            <div class="text-sm text-gray-500 dark:text-gray-400">Cobrado a clientes</div>
            <div class="mt-1 text-2xl font-semibold">{{ $money($summary['charged']) }}</div>
        </div>
        <div class="{{ $card }}">
            <div class="text-sm text-gray-500 dark:text-gray-400">Margen total</div>
            <div class="mt-1 text-2xl font-semibold" style="color:{{ $summary['margin'] < 0 ? '#dc2626' : '#16a34a' }}">{{ $money($summary['margin']) }}</div>
            <div class="text-xs text-gray-500">Promedio por guía: {{ $money($summary['average']) }}</div>
        </div>
        <div class="{{ $card }}">
            <div class="text-sm text-gray-500 dark:text-gray-400">Guías con pérdida</div>
            <div class="mt-1 text-2xl font-semibold" style="color:{{ $summary['losses'] > 0 ? '#dc2626' : 'inherit' }}">{{ $summary['losses'] }}</div>
        </div>
        <div class="{{ $card }}">
            <div class="text-sm text-gray-500 dark:text-gray-400">En revisión / por verificar</div>
            <div class="mt-1 text-2xl font-semibold" style="color:{{ $summary['review'] + $toVerify > 0 ? '#d97706' : 'inherit' }}">{{ $summary['review'] }} / {{ $toVerify }}</div>
        </div>
    </div>

    @if ($summary['carriers'])
        <div class="{{ $card }}" style="margin-top:.75rem">
            <div class="text-sm font-semibold">Por paquetería</div>
            <table style="width:100%;margin-top:.5rem;font-size:.875rem;border-collapse:collapse">
                <thead>
                    <tr class="text-gray-500 dark:text-gray-400" style="text-align:right">
                        <th style="text-align:left;font-weight:500;padding:.25rem 0">Paquetería</th>
                        <th style="font-weight:500">Guías</th>
                        <th style="font-weight:500">Gasto Envia</th>
                        <th style="font-weight:500">Cobrado</th>
                        <th style="font-weight:500">Margen</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($summary['carriers'] as $carrier)
                        <tr style="text-align:right;border-top:1px solid rgba(127,127,127,.15)">
                            <td style="text-align:left;padding:.35rem 0">{{ $carrier['carrier'] }}</td>
                            <td>{{ $carrier['count'] }}</td>
                            <td>{{ $money($carrier['envia']) }}</td>
                            <td>{{ $money($carrier['charged']) }}</td>
                            <td style="font-weight:600;color:{{ $carrier['margin'] < 0 ? '#dc2626' : '#16a34a' }}">{{ $money($carrier['margin']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament-widgets::widget>
