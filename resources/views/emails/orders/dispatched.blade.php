<x-mail::message>
# Tu pedido va en camino

Ya enviamos tu pedido a la dirección que nos indicaste.

@if (! empty($tracking))
<x-mail::panel>
**Paquetería:** {{ $tracking['carrier'] }}<br>
**Número de guía:** {{ $tracking['number'] }}
</x-mail::panel>

@if ($tracking['url'])
<x-mail::button :url="$tracking['url']">
Rastrear mi paquete
</x-mail::button>
@else
Puedes rastrearlo con tu número de guía en la página de {{ $tracking['carrier'] }}.
@endif
@endif

<x-mail::button :url="$orderUrl" color="success">
Ver mi pedido
</x-mail::button>

@include('emails.orders.partials.summary')

¿Necesitas ayuda? Responde a este correo y con gusto te atendemos.
</x-mail::message>
