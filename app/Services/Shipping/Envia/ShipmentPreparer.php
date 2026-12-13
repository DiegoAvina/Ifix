<?php

namespace App\Services\Shipping\Envia;

use App\Exceptions\Shipping\EnviaException;
use App\Models\Shipping\EnviaPreparation;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;

/**
 * Etapa 5: prepara el envío de un pedido pagado. Reutiliza
 * OrderPackageWeight (peso), BoxSelector (caja), EnviaRateService
 * (cotización en paralelo, guardada en el historial) y CarrierSelector
 * (opción según la estrategia). NO compra guías.
 *
 * Con datos poco confiables no cotiza: queda "requiere revisión" con el
 * motivo (p. ej. productos sin peso capturado; nunca se toma el peso por
 * omisión como real).
 *
 * Una preparación por pedido (índice único). Si ya está lista o en
 * revisión no se repite, salvo que el personal la pida de nuevo ($force).
 */
class ShipmentPreparer
{
    /**
     * Pedidos que se preparan (pago confirmado y con stock).
     */
    public const PAID_STATUSES = ['payment-received'];

    /**
     * Minutos tras los cuales un "quoting" se considera interrumpido.
     */
    private const STALE_QUOTING_MINUTES = 10;

    public function __construct(
        private OrderPackageWeight $weights,
        private BoxSelector $boxes,
        private EnviaRateService $rates,
        private CarrierSelector $carriers,
        private EnviaClient $envia,
    ) {}

    public function prepare(Order $order, bool $force = false, ?Staff $staff = null): EnviaPreparation
    {
        $preparation = $this->claim($order, $force, $staff);

        if ($preparation === null) {
            return EnviaPreparation::query()->where('order_id', $order->id)->firstOrFail();
        }

        $started = microtime(true);
        $order->refresh();

        try {
            $result = $this->run($order, $preparation);
        } catch (EnviaException $e) {
            // Fallo técnico de Envia (sin token, token rechazado): se registra y la cola reintenta.
            $preparation->fill(['status' => EnviaPreparation::FAILED, 'error_message' => $e->getMessage()])->save();
            $this->log('envia.preparation_failed', $order, $preparation, $started, ['reason' => $e->reason]);

            throw $e;
        }

        $this->log('envia.preparation', $order, $result, $started);

        return $result;
    }

    /**
     * Toma la preparación del pedido con bloqueo para que dos procesos no
     * coticen a la vez. null = no hay nada que hacer.
     */
    private function claim(Order $order, bool $force, ?Staff $staff): ?EnviaPreparation
    {
        return DB::transaction(function () use ($order, $force, $staff) {
            EnviaPreparation::query()->firstOrCreate(['order_id' => $order->id], ['status' => EnviaPreparation::PENDING]);

            $preparation = EnviaPreparation::query()->where('order_id', $order->id)->lockForUpdate()->first();

            $busy = $preparation->status === EnviaPreparation::QUOTING
                && $preparation->updated_at?->gt(now()->subMinutes(self::STALE_QUOTING_MINUTES));
            $done = in_array($preparation->status, [EnviaPreparation::READY, EnviaPreparation::NEEDS_REVIEW, EnviaPreparation::SKIPPED], true);

            if ($busy || ($done && ! $force)) {
                return null;
            }

            $preparation->fill([
                'status' => EnviaPreparation::QUOTING,
                'runs' => $preparation->runs + 1,
                'staff_id' => $staff?->id,
                'error_message' => null,
                'review_reasons' => null,
            ])->save();

            return $preparation;
        });
    }

    private function run(Order $order, EnviaPreparation $preparation): EnviaPreparation
    {
        // ── ¿Aplica? ──
        $skip = match (true) {
            ! in_array($order->status, self::PAID_STATUSES, true) => "El pedido no está pagado (estado: {$order->status}).",
            EnviaShipment::query()->where('order_id', $order->id)->active()->exists() => 'El pedido ya tiene una guía o un intento en curso.',
            $order->lines->where('type', 'physical')->isEmpty() => 'El pedido no tiene productos físicos.',
            default => null,
        };

        if ($skip) {
            return $this->finish($preparation, EnviaPreparation::SKIPPED, [$skip]);
        }

        $settings = EnviaSetting::current();
        $reasons = [];

        if (! $this->envia->isConfigured()) {
            $reasons[] = 'Falta el token de Envia (ENVIA_TOKEN).';
        }

        if ($settings->carrierList() === []) {
            $reasons[] = 'No hay paqueterías configuradas en Tienda en línea → Envia.';
        }

        // ── Peso: solo datos reales ──
        $weight = $this->weights->forOrder($order);
        if ($weight['missing'] !== []) {
            $reasons[] = 'Productos sin peso capturado: '
                .OrderPackageWeight::names($weight['missing'])
                .'. No se usa el peso por omisión para preparar automáticamente; captura el peso en Lunar (Producto → Envío).';
        }

        // Unidad vacía, desconocida o de longitud: el número no es un peso.
        if ($weight['invalid'] !== []) {
            $reasons[] = 'Unidad de peso inválida: '
                .OrderPackageWeight::invalidList($weight['invalid'])
                .'. Solo se aceptan kg, g y lbs; corrige la unidad en Lunar (Producto → Envío).';
        }

        // ── Caja ──
        $boxChoice = $this->boxes->select($weight['kg']);
        if ($boxChoice['box'] === null) {
            $reasons[] = $boxChoice['reason'];
        }

        $decision = [
            'products_kg' => $weight['kg'],
            'missing_weights' => $weight['missing'],
            'invalid_weights' => $weight['invalid'],
            'estimated_weights' => $weight['estimated'],
            'boxes' => $boxChoice['considered'],
        ];

        if ($reasons !== []) {
            return $this->finish($preparation, EnviaPreparation::NEEDS_REVIEW, $reasons, $decision);
        }

        $box = $boxChoice['box'];
        $packageKg = round($weight['kg'] + $box->weight_kg, 3);

        // ── Cotización (en paralelo, queda en el historial del pedido) ──
        try {
            $quote = $this->rates->quote($order, $box, $packageKg);
        } catch (InvalidArgumentException $e) {
            // Datos (C.P. inválido, sin dirección…): lo revisa el personal.
            return $this->finish($preparation, EnviaPreparation::NEEDS_REVIEW, [$e->getMessage()], $decision + ['box' => $box->label()], [
                'shipping_box_id' => $box->id,
                'weight_kg' => $packageKg,
            ]);
        }

        // ── Selección ──
        $choice = $this->carriers->select($quote, $settings);
        $decision += [
            'box' => $box->label(),
            'package_kg' => $packageKg,
            'strategy' => $choice['strategy'],
            'candidates' => $choice['candidates'],
            'excluded' => $choice['excluded'],
            'carrier_errors' => $quote->carrier_errors,
            'quote_warnings' => $quote->warnings,
        ];

        $attributes = [
            'envia_quote_id' => $quote->id,
            'shipping_box_id' => $box->id,
            'weight_kg' => $packageKg,
            'strategy' => $choice['strategy'],
        ];

        if ($choice['index'] === null) {
            return $this->finish($preparation, EnviaPreparation::NEEDS_REVIEW, [$choice['reason']], $decision, $attributes);
        }

        // Inconsistencias que piden ojos humanos aunque haya opción. Un peso
        // estimado (no verificado) siempre cae aquí: nunca queda "lista".
        $warnings = array_values(array_filter($quote->warnings ?? [], fn ($w) => ! str_starts_with($w, 'Sin peso capturado')));

        return $this->finish(
            $preparation,
            $warnings === [] ? EnviaPreparation::READY : EnviaPreparation::NEEDS_REVIEW,
            $warnings,
            $decision,
            $attributes + [
                'selected_index' => $choice['index'],
                'selected_option' => $choice['option'],
                'prepared_at' => now(),
            ],
        );
    }

    private function finish(EnviaPreparation $preparation, string $status, array $reasons, array $decision = [], array $attributes = []): EnviaPreparation
    {
        $preparation->fill($attributes + [
            'status' => $status,
            'review_reasons' => $reasons ?: null,
            'decision' => $decision ?: $preparation->decision,
        ]);

        if ($status !== EnviaPreparation::READY) {
            $preparation->selected_index = $attributes['selected_index'] ?? null;
            $preparation->selected_option = $attributes['selected_option'] ?? null;
        }

        $preparation->save();

        return $preparation;
    }

    /**
     * Registro sin datos del cliente: pedido, resultado, tiempos y costo elegido.
     */
    private function log(string $message, Order $order, EnviaPreparation $preparation, float $started, array $extra = []): void
    {
        Log::info($message, $extra + [
            'order_id' => $order->id,
            'status' => $preparation->status,
            'strategy' => $preparation->strategy,
            'carrier' => $preparation->selected_option['carrier'] ?? null,
            'service' => $preparation->selected_option['service'] ?? null,
            'price' => $preparation->selected_option['totalPrice'] ?? null,
            'quote_id' => $preparation->envia_quote_id,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }
}
