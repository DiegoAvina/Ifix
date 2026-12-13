@php
    // Días según la zona del C.P. que el cliente escribió (o la zona general).
    $from = $shippingEstimate?->from ?? now()->addDays(2);
    $to = $shippingEstimate?->to ?? now()->addDays(4);
@endphp

<div class="mt-5 space-y-3 rounded-2xl bg-neutral-100 p-4">

    <div class="flex items-start gap-3">
        <span class="material-symbols-outlined mt-0.5 text-xl text-[#bd7710]" aria-hidden="true">local_shipping</span>

        <div class="min-w-0">
            <p class="text-sm text-neutral-700">
                Recíbelo entre
                <span class="font-bold text-neutral-900">{{ $from->locale('es')->translatedFormat('j \\d\\e F') }}</span>
                y
                <span class="font-bold text-neutral-900">{{ $to->locale('es')->translatedFormat('j \\d\\e F') }}</span>
            </p>

            @if ($freeShippingFrom ?? null)
                <p class="mt-0.5 text-xs font-bold text-emerald-700">
                    Envío gratis desde ${{ number_format($freeShippingFrom, 0) }}
                </p>
            @endif
        </div>
    </div>

    <div class="flex items-center gap-3">
        <span class="material-symbols-outlined text-xl text-[#bd7710]" aria-hidden="true">replay</span>
        <p class="text-sm text-neutral-700">Devoluciones fáciles durante 30 días</p>
    </div>

</div>
