<x-mail::message>
# Tu pedido fue entregado

La paquetería nos informa que tu pedido ya se entregó. ¡Gracias por comprar en IFIX!

Si no lo recibiste o llegó algo mal, responde a este correo y lo resolvemos.

<x-mail::button :url="$orderUrl">
Ver mi pedido
</x-mail::button>

@include('emails.orders.partials.summary')
</x-mail::message>
