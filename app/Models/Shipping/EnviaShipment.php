<?php

namespace App\Models\Shipping;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;

/**
 * Intento de compra de una guía de Envia para un pedido.
 *
 *  pending   → se está pidiendo a Envia (o el proceso se interrumpió).
 *  ambiguous → no se sabe si Envia la creó (tiempo agotado, respuesta
 *              rara): bloquea nuevos intentos hasta verificarla.
 *  generated → guía comprada; tiene número de rastreo.
 *  failed    → Envia la rechazó o se verificó que no existe; se puede
 *              volver a intentar.
 *
 * pending, ambiguous y generated son "activas": solo puede haber una por
 * pedido (índice único en active_order_id).
 */
class EnviaShipment extends Model
{
    public const PENDING = 'pending';

    public const AMBIGUOUS = 'ambiguous';

    public const GENERATED = 'generated';

    public const FAILED = 'failed';

    public const ACTIVE = [self::PENDING, self::AMBIGUOUS, self::GENERATED];

    /**
     * Minutos tras los cuales un "pending" se considera interrumpido y se
     * trata como ambiguo (el proceso murió a media compra).
     */
    public const STALE_PENDING_MINUTES = 3;

    protected $fillable = [
        'order_id',
        'active_order_id',
        'envia_quote_id',
        'staff_id',
        'status',
        'carrier',
        'service',
        'option',
        'quoted_price',
        'currency',
        'box',
        'weight_kg',
        'origin',
        'origin_branch',
        'destination',
        'order_reference',
        'tracking_number',
        'tracking_status',
        'tracking_status_at',
        'delivered_at',
        'tracked_at',
        'tracking_review',
        'customer_dispatched_notified_at',
        'customer_delivered_notified_at',
        'folio',
        'envia_shipment_id',
        'track_url',
        'label_url',
        'label_path',
        'total_price',
        'current_balance',
        'error_message',
        'error_code',
        'verification',
        'events',
        'sandbox',
        'requested_at',
        'completed_at',
    ];

    protected $casts = [
        'option' => 'array',
        'quoted_price' => 'float',
        'box' => 'array',
        'weight_kg' => 'float',
        'origin' => 'array',
        'origin_branch' => 'array',
        'destination' => 'array',
        'total_price' => 'float',
        'current_balance' => 'float',
        'error_code' => 'integer',
        'verification' => 'array',
        'events' => 'array',
        'sandbox' => 'boolean',
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
        'tracking_status_at' => 'datetime',
        'delivered_at' => 'datetime',
        'tracked_at' => 'datetime',
        'customer_dispatched_notified_at' => 'datetime',
        'customer_delivered_notified_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(EnviaQuote::class, 'envia_quote_id');
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(EnviaTrackingEvent::class)->latest('id');
    }

    /**
     * Guías generadas que aún no se entregan (las que se rastrean).
     */
    public function scopeInTransit(Builder $query): Builder
    {
        return $query->where('status', self::GENERATED)
            ->whereNotNull('tracking_number')
            ->whereNull('delivered_at');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE);
    }

    public function isGenerated(): bool
    {
        return $this->status === self::GENERATED;
    }

    /**
     * Hay que verificar en Envia antes de permitir otro intento.
     */
    public function needsVerification(): bool
    {
        return $this->status === self::AMBIGUOUS
            || ($this->status === self::PENDING && $this->requested_at?->lt(now()->subMinutes(self::STALE_PENDING_MINUTES)));
    }

    public function hasLabel(): bool
    {
        return $this->isGenerated() && (filled($this->label_path) || filled($this->label_url));
    }

    /**
     * Agrega una entrada a la bitácora de la guía (no guarda).
     */
    public function addEvent(string $message, ?Staff $staff = null): void
    {
        $events = $this->events ?? [];
        $events[] = [
            'at' => now()->toIso8601String(),
            'staff' => $staff ? trim($staff->first_name.' '.$staff->last_name) : null,
            'message' => $message,
        ];

        $this->events = $events;
    }

    /**
     * A dónde se entrega el paquete a la paquetería (instrucción para el
     * personal). Solo para guías generadas.
     */
    public function handoffInstructions(): ?string
    {
        if (! $this->isGenerated()) {
            return null;
        }

        $branch = $this->origin_branch;

        if (is_array($branch) && filled($branch['code'] ?? null)) {
            return sprintf(
                'Llevar a sucursal %s %s · %s · %s · Horario: %s',
                $this->option['carrierDescription'] ?? ucfirst($this->carrier),
                $branch['code'],
                $branch['name'] ?? '',
                $branch['address'] ?? '',
                $branch['hours'] ?? 'confírmalo con la sucursal',
            );
        }

        return 'Recolección a domicilio: coordínala con la paquetería.';
    }

    /**
     * Datos de rastreo para el correo al cliente: guía generada más reciente
     * del pedido. El enlace de Envia solo si es https.
     *
     * @return array{carrier: string, number: string, url: ?string}|null
     */
    public static function customerTracking(int $orderId): ?array
    {
        $shipment = static::query()
            ->where('order_id', $orderId)
            ->where('status', self::GENERATED)
            ->whereNotNull('tracking_number')
            ->latest('id')
            ->first();

        return $shipment?->trackingForCustomer();
    }

    /**
     * Paquetería, número de guía y enlace de rastreo de Envia (solo https).
     *
     * @return array{carrier: string, number: string, url: ?string}
     */
    public function trackingForCustomer(): array
    {
        $url = is_string($this->track_url) ? trim($this->track_url) : '';

        return [
            'carrier' => (string) ($this->option['carrierDescription'] ?? ucfirst($this->carrier)),
            'number' => (string) $this->tracking_number,
            'url' => str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : null,
        ];
    }

    /**
     * Avisos al cliente por correo (etapa 8), para el panel. Solo guías generadas.
     */
    public function customerNoticesSummary(): ?string
    {
        if (! $this->isGenerated()) {
            return null;
        }

        $tz = config('app.timezone');
        $at = fn ($date) => $date ? $date->timezone($tz)->format('d/m/Y H:i') : 'no';

        return 'Enviado: '.$at($this->customer_dispatched_notified_at)
            .' · Entregado: '.$at($this->customer_delivered_notified_at);
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->needsVerification() => 'Por verificar en Envia',
            $this->status === self::PENDING => 'Generando…',
            $this->status === self::GENERATED => 'Guía generada',
            $this->status === self::FAILED => 'No generada',
            default => $this->status,
        };
    }

    public function statusColor(): string
    {
        return match (true) {
            $this->needsVerification() => 'warning',
            $this->status === self::PENDING => 'info',
            $this->status === self::GENERATED => 'success',
            default => 'danger',
        };
    }
}
