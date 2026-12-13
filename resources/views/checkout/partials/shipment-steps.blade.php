{{-- Pasos del avance del envío. Se re-renderiza al actualizarse el envío (OrderController::shipment). --}}
    @if ($shipment['steps'])
        <ol class="mt-4 grid gap-3 sm:grid-cols-4" aria-label="Avance del envío">
            @foreach ($shipment['steps'] as $step)
                <li @class([
                    'rounded-xl border px-3 py-2 text-sm',
                    'border-emerald-200 bg-emerald-50 dark:border-emerald-500/30 dark:bg-emerald-500/10' => $step['done'],
                    'border-neutral-200 text-neutral-400 dark:border-white/10 dark:text-neutral-500' => ! $step['done'],
                ]) @if ($step['current']) aria-current="step" @endif>
                    <p class="flex items-center gap-1 font-bold {{ $step['done'] ? 'text-emerald-800 dark:text-emerald-300' : '' }}">
                        <span class="material-symbols-outlined text-base" aria-hidden="true">{{ $step['done'] ? 'check_circle' : 'radio_button_unchecked' }}</span>
                        {{ $step['label'] }}
                    </p>
                    @if ($step['at'])
                        <p class="mt-0.5 text-xs text-neutral-600 dark:text-neutral-400">{{ $step['at']->locale('es')->translatedFormat('d M, H:i') }}</p>
                    @endif
                    @if ($step['location'])
                        <p class="text-xs text-neutral-500">{{ $step['location'] }}</p>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
