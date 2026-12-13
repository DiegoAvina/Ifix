{{--
    Bloque "Envío" del pedido para el cliente (etapa 9). Datos de
    CustomerShipmentView: nunca costos, caja, sucursal ni notas internas.
    $shipment: array|null
    $orderId: int|null — con él, el bloque se actualiza solo (consulta
    OrderController::shipment) sin recargar la página.
    $scene: bool — true solo en el detalle del pedido: muestra la escena
    3D (resources/js/shipment-scene) y las tarjetas de pasos. En "Mis
    pedidos" (false) se muestra una barra de avance compacta.

    La escena 3D es decorativa: el avance real, accesible, está en los pasos.
--}}
@php($scene = $scene ?? false)
@if ($shipment)
    <section class="customer-shipment" aria-label="Envío del pedido"
        data-shipment
        data-shipment-state="{{ $shipment['state'] }}"
        @if ($orderId ?? null)
            data-shipment-order="{{ $orderId }}"
            data-shipment-url="{{ $scene ? route('orders.shipment', $orderId) : route('orders.shipment', [$orderId, 'vista' => 'lista']) }}"
        @endif>
        <div data-shipment-head>
            @include('checkout.partials.shipment-head', ['shipment' => $shipment])
        </div>

        @if ($scene)
            <div class="shipment-scene relative mt-4 aspect-[4/3] overflow-hidden rounded-2xl sm:aspect-[21/8] border border-neutral-200 bg-gradient-to-b from-sky-200 to-emerald-100 dark:border-white/10 dark:from-slate-900 dark:to-slate-800"
                data-shipment-scene aria-hidden="true">
                <p class="shipment-scene__caption pointer-events-none absolute bottom-3 left-3 rounded-full bg-black/45 px-3 py-1 text-xs font-bold text-white backdrop-blur-sm" data-shipment-caption>{{ $shipment['headline'] }}</p>
            </div>
        @endif

        <div data-shipment-steps>
            @include($scene ? 'checkout.partials.shipment-steps' : 'checkout.partials.shipment-progress', ['shipment' => $shipment])
        </div>

        <p class="sr-only" role="status" aria-live="polite" data-shipment-status></p>
    </section>
@endif
