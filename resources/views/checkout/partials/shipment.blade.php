{{--
    Bloque "Envío" del pedido para el cliente (etapa 9). Datos de
    CustomerShipmentView: nunca costos, caja, sucursal ni notas internas.
    $shipment: array|null
--}}
@if ($shipment)
    <section class="customer-shipment" aria-label="Envío del pedido">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-xl text-[#bd7710]" aria-hidden="true">local_shipping</span>
                <h3 class="font-extrabold">Envío</h3>
                <span @class([
                    'inline-flex rounded-full px-3 py-1 text-xs font-bold',
                    'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' => $shipment['state'] === 'delivered',
                    'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-300' => $shipment['state'] === 'review',
                    'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300' => ! in_array($shipment['state'], ['delivered', 'review'], true),
                ])>{{ $shipment['headline'] }}</span>
                @if ($shipment['test'])
                    <span class="inline-flex rounded-full bg-red-100 px-3 py-1 text-xs font-bold text-red-800 dark:bg-red-500/15 dark:text-red-300">Guía de prueba</span>
                @endif
            </div>

            @if ($shipment['tracking']['url'] ?? null)
                <a href="{{ $shipment['tracking']['url'] }}" target="_blank" rel="noopener noreferrer"
                    class="inline-flex items-center gap-2 rounded-xl bg-[#f5a623] px-4 py-2 text-sm font-extrabold text-neutral-950 transition hover:bg-amber-400">
                    <span class="material-symbols-outlined text-lg" aria-hidden="true">travel_explore</span>
                    Rastrear mi paquete
                </a>
            @endif
        </div>

        @if ($shipment['tracking'])
            <div class="mt-3 flex flex-wrap items-center gap-x-6 gap-y-1 text-sm text-neutral-600 dark:text-neutral-400">
                <p>Paquetería: <span class="font-semibold text-neutral-900 dark:text-white">{{ $shipment['tracking']['carrier'] }}</span></p>
                <p class="flex items-center gap-1" x-data="{ copied: false }">
                    Número de guía:
                    <span class="font-semibold text-neutral-900 dark:text-white">{{ $shipment['tracking']['number'] }}</span>
                    <button type="button"
                        class="inline-flex items-center text-neutral-500 transition hover:text-[#bd7710]"
                        x-on:click="navigator.clipboard?.writeText(@js($shipment['tracking']['number'])); copied = true; setTimeout(() => copied = false, 2000)"
                        aria-label="Copiar número de guía">
                        <span class="material-symbols-outlined text-base" aria-hidden="true" x-text="copied ? 'check' : 'content_copy'">content_copy</span>
                    </button>
                    <span class="sr-only" role="status" x-text="copied ? 'Número de guía copiado' : ''"></span>
                </p>
            </div>
            @unless ($shipment['tracking']['url'])
                <p class="mt-1 text-xs text-neutral-500">Puedes rastrearlo con tu número de guía en la página de {{ $shipment['tracking']['carrier'] }}.</p>
            @endunless
        @else
            <p class="mt-2 text-sm text-neutral-600 dark:text-neutral-400">Tu pago está confirmado. Aquí verás el número de guía y el avance cuando la paquetería recoja tu paquete.</p>
        @endif

        @if ($shipment['review'])
            <p class="mt-3 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-900 dark:bg-amber-500/10 dark:text-amber-300">{{ $shipment['review'] }}</p>
        @endif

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
    </section>
@endif
