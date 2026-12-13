<?php

namespace App\Models\Shipping;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lunar\Models\Order;

/**
 * Preparación automática del envío de un pedido (etapa 5): caja, peso,
 * cotización y opción elegida según la estrategia del panel. Una por
 * pedido. No compra guías: deja el pedido listo para generarla.
 *
 *  pending      → en cola.
 *  quoting      → consultando a Envia.
 *  ready        → hay caja real, datos verificados, cotización y opción
 *                 elegida: "Listo para generar guía".
 *  needs_verification → pesos o medidas estimados: no se cotiza hasta
 *                 pesar y medir ("Requiere verificación física").
 *  needs_review → faltan datos o algo no cuadra: lo revisa el personal.
 *  failed       → error técnico (p. ej. Envia sin respuesta); se reintenta.
 *  skipped      → no aplica (cancelado, sin productos físicos, ya tiene guía).
 *
 * "decision" guarda el registro de la selección: candidatos, descartados
 * con su motivo, puntuación y la opción ganadora.
 */
class EnviaPreparation extends Model
{
    public const PENDING = 'pending';

    public const QUOTING = 'quoting';

    public const READY = 'ready';

    public const NEEDS_REVIEW = 'needs_review';

    public const NEEDS_VERIFICATION = 'needs_verification';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = [
        'order_id',
        'status',
        'data_trust',
        'envia_quote_id',
        'shipping_box_id',
        'weight_kg',
        'strategy',
        'selected_index',
        'selected_option',
        'review_reasons',
        'decision',
        'error_message',
        'runs',
        'staff_id',
        'prepared_at',
    ];

    protected $casts = [
        'weight_kg' => 'float',
        'selected_index' => 'integer',
        'selected_option' => 'array',
        'review_reasons' => 'array',
        'decision' => 'array',
        'runs' => 'integer',
        'prepared_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(EnviaQuote::class, 'envia_quote_id');
    }

    public function box(): BelongsTo
    {
        return $this->belongsTo(ShippingBox::class, 'shipping_box_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => 'En cola',
            self::QUOTING => 'Cotizando…',
            self::READY => 'Listo para generar guía',
            self::NEEDS_REVIEW => 'Requiere revisión',
            self::NEEDS_VERIFICATION => 'Requiere verificación física',
            self::FAILED => 'Error, se reintentará',
            self::SKIPPED => 'No aplica',
            default => $this->status,
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::READY => 'success',
            self::NEEDS_REVIEW, self::NEEDS_VERIFICATION => 'warning',
            self::FAILED => 'danger',
            self::PENDING, self::QUOTING => 'info',
            default => 'gray',
        };
    }
}
