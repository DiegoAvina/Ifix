<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('orders:expire-unpaid')->hourly()->withoutOverlapping();

// Respaldo del webhook de Mercado Pago (ver ReconcileMercadoPagoPayments).
Schedule::command('payments:mercadopago:reconcile')->everyFiveMinutes()->withoutOverlapping();

// Respaldo de la preparación de envíos con Envia (etapa 5): encola los
// pedidos pagados que no se prepararon. No compra guías.
Schedule::command('envia:preparar --pendientes')->everyFifteenMinutes()->withoutOverlapping();

// Respaldo del webhook de rastreo de Envia (etapa 7): cada hora revisa las
// guías no entregadas que llevan más de ENVIA_TRACKING_INTERVAL_HOURS
// (2 por defecto) sin consultarse. Solo lectura en Envia.
Schedule::command('envia:rastrear')->hourly()->withoutOverlapping();

// Correos en cola (pago recibido, pedido nuevo al personal, enviado…). Así
// basta con el cron del scheduler (o `schedule:work`): no hace falta dejar
// un `queue:work` corriendo aparte. Si ese worker existe, no estorba.
// Hasta 3 intentos, 1 minuto entre cada uno; los que fallen quedan en
// failed_jobs (ver `php artisan correos:diagnostico`).
Schedule::command('queue:work --stop-when-empty --tries=3 --backoff=60 --max-time=50')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// Señal de vida del scheduler: `correos:diagnostico` la usa para saber si el cron corre.
Schedule::call(fn () => Cache::forever('scheduler.heartbeat', now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');
