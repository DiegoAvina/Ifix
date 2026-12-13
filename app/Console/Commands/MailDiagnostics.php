<?php

namespace App\Console\Commands;

use App\Services\Order\StaffOrderNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Lunar\Models\Order;
use Throwable;

/**
 * Revisa por qué no salen los correos: configuración, scheduler, cola,
 * fallos, destinatarios del personal y, con --enviar, prueba el SMTP.
 * No muestra contraseñas.
 *
 *   php artisan correos:diagnostico
 *   php artisan correos:diagnostico --enviar=tu@correo.com
 */
class MailDiagnostics extends Command
{
    protected $signature = 'correos:diagnostico {--enviar= : Envía un correo de prueba (sin cola) a esta dirección}';

    protected $description = 'Revisa la configuración de correo, la cola y los avisos de pedido';

    private int $problems = 0;

    public function handle(): int
    {
        $this->section('Configuración');
        $this->checkConfig();

        $this->section('Scheduler (cron)');
        $this->checkScheduler();

        $this->section('Cola de correos');
        $this->checkQueue();

        $this->section('Destinatarios del aviso al personal');
        $this->checkRecipients();

        $this->section('Pedidos pagados (últimos 7 días)');
        $this->checkOrders();

        if ($to = $this->option('enviar')) {
            $this->section('Prueba de envío');
            $this->sendTest($to);
        }

        $this->newLine();
        $this->problems === 0
            ? $this->info('Sin problemas detectados.')
            : $this->error("{$this->problems} problema(s): revisa las líneas marcadas con ✗.");

        return $this->problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function checkConfig(): void
    {
        $mailer = config('mail.default');
        $settings = config("mail.mailers.{$mailer}", []);

        $this->line('  Entorno: '.app()->environment().' · '.config('app.url'));
        $this->line("  Mailer: {$mailer}".(isset($settings['host']) ? " · {$settings['host']}:{$settings['port']}" : ''));
        $this->line('  Remitente: '.config('mail.from.address'));

        if (in_array($mailer, ['log', 'array'], true)) {
            $this->bad("MAIL_MAILER={$mailer}: los correos NO se envían, solo se guardan en el log. En producción debe ser smtp.");
        } elseif ($mailer === 'smtp') {
            filled($settings['username'] ?? null) && filled($settings['password'] ?? null)
                ? $this->ok('Usuario y contraseña SMTP configurados.')
                : $this->bad('Falta MAIL_USERNAME o MAIL_PASSWORD.');

            if (($settings['host'] ?? '') === '127.0.0.1' || ($settings['host'] ?? '') === 'localhost') {
                $this->warnLine('MAIL_HOST apunta a esta misma máquina (¿Mailpit?): ahí los correos no llegan a nadie.');
            }
        }

        if (str_ends_with((string) config('mail.from.address'), 'example.com')) {
            $this->bad('MAIL_FROM_ADDRESS sigue con el valor de ejemplo.');
        }

        $queue = config('queue.default');
        $this->line("  Cola: {$queue}");

        if ($queue === 'sync') {
            $this->warnLine('QUEUE_CONNECTION=sync: los correos salen al momento, pero un SMTP lento hace esperar al cliente.');
        }
    }

    private function checkScheduler(): void
    {
        $heartbeat = Cache::get('scheduler.heartbeat');

        if (! $heartbeat) {
            $this->bad('No hay registro de que el scheduler haya corrido nunca. Falta el cron: * * * * * php artisan schedule:run');

            return;
        }

        $minutes = (int) Carbon::parse($heartbeat)->diffInMinutes(now());

        $minutes <= 3
            ? $this->ok("El scheduler corrió hace {$minutes} min (procesa la cola y revisa pagos de Mercado Pago).")
            : $this->bad("El scheduler no corre desde hace {$minutes} min. Revisa el cron de schedule:run.");
    }

    private function checkQueue(): void
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            $this->line('  (Cola distinta de "database": no se revisan pendientes.)');
        } else {
            $pending = DB::table('jobs')->count();
            $oldest = DB::table('jobs')->min('created_at');

            if ($pending === 0) {
                $this->ok('No hay correos esperando en la cola.');
            } else {
                $age = (int) Carbon::createFromTimestamp($oldest)->diffInMinutes(now());
                $age > 5
                    ? $this->bad("{$pending} trabajo(s) esperando; el más viejo hace {$age} min. Nadie está procesando la cola.")
                    : $this->ok("{$pending} trabajo(s) en cola (el más viejo hace {$age} min).");

                foreach (DB::table('jobs')->orderBy('id')->limit(5)->get() as $job) {
                    $name = json_decode($job->payload, true)['displayName'] ?? '?';
                    $this->line('    · '.class_basename($name).' · '.Carbon::createFromTimestamp($job->created_at)->format('Y-m-d H:i'));
                }
            }
        }

        if (! Schema::hasTable('failed_jobs')) {
            return;
        }

        $failed = DB::table('failed_jobs')->count();

        if ($failed === 0) {
            $this->ok('No hay correos fallidos.');

            return;
        }

        $this->bad("{$failed} trabajo(s) fallaron. Últimos errores:");

        foreach (DB::table('failed_jobs')->orderByDesc('id')->limit(3)->get() as $job) {
            $name = json_decode($job->payload, true)['displayName'] ?? '?';
            $error = mb_strimwidth((string) strtok((string) $job->exception, "\n"), 0, 200, '…');
            $this->line("    · {$job->failed_at} · ".class_basename($name));
            $this->line("      {$error}");
        }

        $this->line('    Corrige la causa y reintenta con: php artisan queue:retry all');
    }

    private function checkRecipients(): void
    {
        $recipients = StaffOrderNotifier::recipients();

        if ($recipients->isEmpty()) {
            $this->bad('Nadie recibe el aviso de pedido nuevo. Da permiso de pedidos (o admin) a alguien en Lunar → Personal, o pon ORDER_NOTIFY_EMAILS en el .env.');

            return;
        }

        $this->ok($recipients->count().' destinatario(s):');

        foreach ($recipients as $email) {
            $this->line("    · {$email}");
        }
    }

    private function checkOrders(): void
    {
        $orders = Order::query()
            ->whereNotNull('placed_at')
            ->where('placed_at', '>=', now()->subDays(7))
            ->orderByDesc('placed_at')
            ->limit(5)
            ->get();

        $awaiting = Order::query()->where('status', 'awaiting-payment')->where('created_at', '>=', now()->subDays(7))->count();

        if ($orders->isEmpty()) {
            $this->line('  Ningún pedido pagado en 7 días: sin pago confirmado no se manda ningún aviso.');
        }

        foreach ($orders as $order) {
            $this->line("    · {$order->reference} · {$order->status} · ".$order->placed_at->timezone('America/Mexico_City')->format('Y-m-d H:i'));
        }

        if ($awaiting > 0) {
            $this->warnLine("{$awaiting} pedido(s) de esta semana siguen \"esperando pago\". Si el cliente sí pagó, el webhook de Mercado Pago no llegó y el scheduler tampoco lo ha conciliado.");
        }
    }

    private function sendTest(string $to): void
    {
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->bad("\"{$to}\" no es un correo válido.");

            return;
        }

        try {
            Mail::raw(
                'Correo de prueba de la tienda IFIX ('.config('app.url').'). Si te llegó, el envío de correos funciona.',
                fn ($message) => $message->to($to)->subject('Prueba de correo IFIX'),
            );
            $this->ok("Enviado a {$to} sin usar la cola. Revisa la bandeja (y spam).");
        } catch (Throwable $exception) {
            $this->bad('El servidor de correo rechazó el envío: '.mb_strimwidth($exception->getMessage(), 0, 300, '…'));
        }
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    private function ok(string $message): void
    {
        $this->line("  <fg=green>✓</> {$message}");
    }

    private function warnLine(string $message): void
    {
        $this->line("  <fg=yellow>!</> {$message}");
    }

    private function bad(string $message): void
    {
        $this->problems++;
        $this->line("  <fg=red>✗</> {$message}");
    }
}
