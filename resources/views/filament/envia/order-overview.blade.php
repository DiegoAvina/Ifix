{{--
    Bloque "Envío" de la columna derecha del pedido (OrderShippingOverview):
    qué sigue con su botón, avisos con "a dónde ir a corregirlo", datos clave
    y los pasos del envío. Los botones montan las acciones del encabezado.
--}}
@php
    /** @var array $overview */
    $overview ??= $getState();
    $next = $overview['next'];
    $tones = [
        'primary' => ['#2563eb', 'rgba(37,99,235,.08)'],
        'success' => ['#16a34a', 'rgba(22,163,74,.08)'],
        'info' => ['#0284c7', 'rgba(2,132,199,.08)'],
        'warning' => ['#d97706', 'rgba(217,119,6,.10)'],
        'danger' => ['#dc2626', 'rgba(220,38,38,.08)'],
        'gray' => ['#6b7280', 'rgba(107,114,128,.08)'],
    ];
    [$accent, $tint] = $tones[$next['tone']] ?? $tones['gray'];
    $dot = [
        'done' => ['✓', '#16a34a', '#fff'],
        'current' => ['●', $accent, '#fff'],
        'problem' => ['!', '#d97706', '#fff'],
        'todo' => ['', 'transparent', 'inherit'],
    ];
@endphp

<div style="display:flex;flex-direction:column;gap:1rem;font-size:.875rem;line-height:1.4">
    {{-- Qué sigue --}}
    <div style="border-left:4px solid {{ $accent }};background:{{ $tint }};border-radius:.5rem;padding:.75rem .9rem">
        <div style="font-size:.7rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;opacity:.6">Qué sigue</div>
        <div style="font-size:1rem;font-weight:700;margin-top:.15rem">{{ $next['title'] }}</div>
        @if ($next['text'])
            <div style="margin-top:.25rem">{{ $next['text'] }}</div>
        @endif
        @if ($overview['sandbox'])
            <div style="margin-top:.35rem;color:#b45309;font-size:.8rem">Guía de pruebas (sandbox): no es real.</div>
        @endif

        @if ($next['action'] || $next['url'])
            <div style="margin-top:.65rem">
                @if ($next['url'])
                    <x-filament::button tag="a" :href="$next['url']" target="_blank" icon="heroicon-o-printer" size="sm">
                        {{ $next['action_label'] }}
                    </x-filament::button>
                @else
                    <x-filament::button wire:click="mountAction('{{ $next['action'] }}')" size="sm" :color="in_array($next['tone'], ['warning', 'danger']) ? 'warning' : 'primary'">
                        {{ $next['action_label'] }}
                    </x-filament::button>
                @endif
            </div>
        @endif
    </div>

    {{-- Qué falta corregir --}}
    @if ($overview['problems'])
        <div>
            <div style="font-weight:600;margin-bottom:.3rem">{{ count($overview['problems']) === 1 ? 'Qué falta' : 'Qué falta ('.count($overview['problems']).')' }}</div>
            <ul style="margin:0;padding-left:1.1rem;list-style:disc;display:flex;flex-direction:column;gap:.2rem;color:#b45309">
                @foreach ($overview['problems'] as $problem)
                    <li>{{ $problem }}</li>
                @endforeach
            </ul>
            @include('filament.envia.fix-links', ['links' => $overview['links']])
        </div>
    @endif

    {{-- Datos clave --}}
    @if ($overview['facts'])
        <dl style="margin:0;display:flex;flex-direction:column;gap:.45rem">
            @foreach ($overview['facts'] as $fact)
                <div>
                    <dt style="font-size:.75rem;opacity:.6">{{ $fact['label'] }}</dt>
                    <dd style="margin:0;font-weight:500">
                        @if ($fact['copy'] ?? false)
                            <span style="font-family:ui-monospace,monospace;font-size:.95rem;cursor:copy"
                                x-data
                                x-on:click="navigator.clipboard.writeText(@js($fact['value'])); $tooltip('Copiado', { timeout: 1500 })"
                                title="Clic para copiar" role="button" tabindex="0">{{ $fact['value'] }}</span>
                            <span style="opacity:.5;font-size:.75rem">(clic para copiar)</span>
                        @else
                            {{ $fact['value'] }}
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    @endif

    {{-- Pasos --}}
    <ol style="margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:.35rem">
        @foreach ($overview['steps'] as $step)
            @php([$symbol, $bg, $fg] = $dot[$step['state']])
            <li style="display:flex;align-items:center;gap:.55rem;{{ $step['state'] === 'todo' ? 'opacity:.5' : '' }}">
                <span aria-hidden="true" style="flex:none;display:inline-flex;align-items:center;justify-content:center;width:1.25rem;height:1.25rem;border-radius:9999px;font-size:.7rem;font-weight:700;background:{{ $bg }};color:{{ $fg }};border:2px solid {{ $step['state'] === 'todo' ? 'rgba(127,127,127,.45)' : $bg }}">{{ $symbol }}</span>
                <span style="{{ in_array($step['state'], ['current', 'problem']) ? 'font-weight:700' : '' }}">{{ $step['label'] }}</span>
                <span class="sr-only">({{ ['done' => 'hecho', 'current' => 'paso actual', 'problem' => 'requiere atención', 'todo' => 'pendiente'][$step['state']] }})</span>
            </li>
        @endforeach
    </ol>
</div>
