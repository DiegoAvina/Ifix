<?php

/*
|--------------------------------------------------------------------------
| Envia.com (guías de paquetería desde el panel de Lunar)
|--------------------------------------------------------------------------
|
| Solo se usa en el panel: el checkout sigue cobrando con las tarifas de
| "Ajustes de envío" (config/shipping.php y StandardShippingModifier).
| Toda la comunicación pasa por App\Services\Shipping\Envia\EnviaClient.
|
| Envia tiene tres servicios (docs.envia.com/docs/authentication):
|   - Envíos (cotizar, guías, rastreo, cancelar)
|       pruebas:  https://api-test.envia.com      real: https://api.envia.com
|   - Administración (paqueterías, webhooks)
|       pruebas:  https://queries.test.envia.com  real: https://queries.envia.com
|   - Códigos postales: https://geocodes.envia.com (sin token, sin pruebas)
|
| El token de pruebas solo funciona con los hosts de pruebas, y el real
| solo con los reales. NUNCA se manda al navegador.
|
*/

return [

    'token' => env('ENVIA_TOKEN'),

    'base_url' => rtrim((string) env('ENVIA_BASE_URL', 'https://api-test.envia.com'), '/'),

    'queries_url' => rtrim((string) env('ENVIA_QUERIES_URL', 'https://queries.test.envia.com'), '/'),

    'geocodes_url' => rtrim((string) env('ENVIA_GEOCODES_URL', 'https://geocodes.envia.com'), '/'),

    /*
    | Segundos de espera. Generar una guía tarda más que cotizar; si se
    | agota el tiempo, la guía puede haberse creado y cobrado igual, así
    | que esa petición nunca se reintenta sola.
    */
    'timeout' => (int) env('ENVIA_TIMEOUT', 20),

    'label_timeout' => (int) env('ENVIA_LABEL_TIMEOUT', 60),

    'connect_timeout' => 5,

    /*
    | Interruptor de seguridad: mientras sea false, generar y cancelar guías
    | está bloqueado (no se consume saldo). Cotizar, rastrear y consultar
    | paqueterías sí funcionan. Activarlo solo cuando todo esté probado.
    */
    'labels_enabled' => (bool) env('ENVIA_LABELS_ENABLED', false),

    'country' => 'MX',

    'currency' => 'MXN',

    /*
    | Etiqueta de la guía (docs.envia.com/reference/create-shipping-label):
    | printFormat PDF | PNG | ZPL | ZPLII | EPL;
    | printSize PAPER_4X6 | PAPER_7X4.75 | STOCK_4X6 | PAPER_LETTER.
    */
    'print_format' => 'PDF',

    'print_size' => env('ENVIA_PRINT_SIZE', 'STOCK_4X6'),

    /*
    | Horas que vale una cotización para comprar una guía con ella. Pasado
    | ese tiempo hay que volver a cotizar (los precios cambian).
    */
    'quote_valid_hours' => (int) env('ENVIA_QUOTE_VALID_HOURS', 24),

    /*
    | Etapa 5: al confirmarse el pago, preparar el envío en la cola (caja,
    | cotización y opción elegida). No compra guías. El panel (Tienda en línea
    | → Envia) también tiene su interruptor; deben estar encendidos ambos.
    */
    'auto_prepare' => (bool) env('ENVIA_AUTO_PREPARE', true),

    /*
    | Etapa 7: rastreo. Envia avisa a POST /webhooks/envia (tipo
    | simpleTracking, evento tracking.simple) firmando cada aviso con
    | HMAC-SHA256 ("Signing secret" del webhook, 64 caracteres). Sin
    | secreto, el endpoint rechaza todo. Cada aviso tiene una vigencia
    | (Envia reintenta durante ~4 minutos con la hora original).
    | El respaldo (envia:rastrear) consulta las guías no entregadas.
    */
    'webhook_secret' => env('ENVIA_WEBHOOK_SECRET'),

    'webhook_tolerance_seconds' => 600,

    'tracking_interval_hours' => (int) env('ENVIA_TRACKING_INTERVAL_HOURS', 2),

];
