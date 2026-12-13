{{--
    Barra de avance compacta del envío para "Mis pedidos". Se re-renderiza
    al actualizarse el envío (OrderController::shipment con vista=lista).
    Los puntos quedan al centro de cada columna: la barra va del 12.5 % al
    87.5 % del ancho.
--}}
@php
    $steps = $shipment['steps'] ?: collect(\App\Services\Shipping\Envia\CustomerShipmentView::STEPS)
        ->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'done' => $key === 'preparing', 'current' => $key === 'preparing', 'at' => null, 'location' => null])
        ->values()->all();
    $index = max(0, (int) collect($steps)->search(fn ($step) => $step['current']));
    $fill = $index / max(1, count($steps) - 1) * 75;
    $review = $shipment['state'] === 'review';
    $delivered = $shipment['state'] === 'delivered';
@endphp
<div class="mt-5" x-data="{ fill: 0 }" x-init="requestAnimationFrame(() => fill = {{ $fill }})">
    <div class="relative h-8" aria-hidden="true">
        <div class="absolute left-[12.5%] right-[12.5%] top-1/2 h-1.5 -translate-y-1/2 rounded-full bg-neutral-200 dark:bg-white/10"></div>
        <div @class([
                'absolute left-[12.5%] top-1/2 h-1.5 -translate-y-1/2 rounded-full transition-[width] duration-1000 ease-out',
                'bg-amber-500' => $review,
                'bg-emerald-500' => ! $review,
            ])
            style="width: {{ $fill }}%" x-bind:style="`width: ${fill}%`"></div>

        @foreach ($steps as $i => $step)
            <span @class([
                'absolute top-1/2 grid h-4 w-4 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full border-2',
                'border-emerald-500 bg-emerald-500' => $step['done'] && ! ($review && $step['current']),
                'border-amber-500 bg-amber-500' => $review && $step['current'],
                'border-neutral-300 bg-white dark:border-white/20 dark:bg-neutral-900' => ! $step['done'],
            ]) style="left: {{ 12.5 + $i * 25 }}%"></span>
        @endforeach

        {{-- La camioneta viaja en la punta de la barra. --}}
        <span class="absolute top-1/2 grid h-8 w-8 -translate-x-1/2 -translate-y-1/2 place-items-center rounded-full shadow-md ring-4 ring-white transition-[left] duration-1000 ease-out dark:ring-neutral-900 {{ $review ? 'bg-amber-500' : ($delivered ? 'bg-emerald-500' : 'bg-[#f5a623]') }}"
            style="left: {{ 12.5 + $fill }}%" x-bind:style="`left: ${12.5 + fill}%`">
            <span class="material-symbols-outlined text-lg text-neutral-950" aria-hidden="true">{{ $delivered ? 'home' : ($review ? 'priority_high' : 'local_shipping') }}</span>
        </span>
    </div>

    <ol class="mt-2 grid grid-cols-4 gap-2 text-center" aria-label="Avance del envío">
        @foreach ($steps as $step)
            <li @if ($step['current']) aria-current="step" @endif>
                <p @class([
                    'text-xs font-bold sm:text-sm',
                    'text-emerald-700 dark:text-emerald-300' => $step['done'],
                    'text-neutral-400 dark:text-neutral-500' => ! $step['done'],
                ])>
                    <span class="sr-only">{{ $step['done'] ? 'Completado:' : 'Pendiente:' }}</span>
                    {{ $step['label'] }}
                </p>
                @if ($step['at'])
                    <p class="mt-0.5 text-[11px] text-neutral-600 dark:text-neutral-400">{{ $step['at']->locale('es')->translatedFormat('d M, H:i') }}</p>
                @endif
                @if ($step['location'])
                    <p class="text-[11px] text-neutral-500">{{ $step['location'] }}</p>
                @endif
            </li>
        @endforeach
    </ol>
</div>
