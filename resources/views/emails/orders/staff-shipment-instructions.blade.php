<x-mail::message>
# Pedido {{ $reference }}: guía lista

@if ($shipment->sandbox)
**PRUEBA (sandbox de Envia): no lleves este paquete a ningún lado.**
@endif

**Paquetería:** {{ $carrier }} · {{ $service }}<br>
**Número de guía:** {{ $shipment->tracking_number }}

## 1. Empaca
**Caja:** {{ $box }} · **Peso del paquete:** {{ $weight }} kg

@foreach ($lines as $line)
- {{ $line['quantity'] }} × {{ $line['name'] }}@if ($line['option']) ({{ $line['option'] }})@endif · SKU {{ $line['sku'] }}
@endforeach

## 2. Pega la etiqueta
@if ($hasLabel)
La etiqueta va **adjunta en PDF**. Imprímela y pégala en la caja sin tapar el código de barras.
@else
La etiqueta no se adjuntó: descárgala desde el panel.
@endif

<x-mail::button :url="$labelUrl">
Abrir la etiqueta
</x-mail::button>

## 3. Entrega el paquete
@if ($branch)
**Llévalo a la sucursal {{ $carrier }} {{ $branch['code'] }}:**

**{{ $branch['name'] }}**<br>
{{ $branch['address'] }}<br>
**Horario:** {{ $branch['hours'] ?? 'no disponible en Envia: confírmalo con la sucursal antes de ir.' }}

Entrégalo con la etiqueta pegada. Cuando la paquetería lo registre, el pedido pasará solo a "Enviado".
@else
Es un servicio **puerta a puerta**: la paquetería recoge el paquete en la tienda. Coordina la recolección con {{ $carrier }} (fuera del sistema). Cuando lo recojan, el pedido pasará solo a "Enviado".
@endif

@if ($orderUrl)
<x-mail::button :url="$orderUrl" color="success">
Abrir el pedido en Lunar
</x-mail::button>
@endif

La etiqueta y el pedido solo se abren con una cuenta del panel.
</x-mail::message>
