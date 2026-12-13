<?php

namespace App\Models\Shipping;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un aviso de rastreo (webhook de Envia o consulta de respaldo).
 *
 * result:
 *  applied   → actualizó el estado de la guía.
 *  old       → llegó tarde: la guía ya tenía un estado más reciente.
 *  review    → aplicado o no, requiere revisión (estado de alerta o no documentado).
 *  unmatched → la guía no es de IFIX (o aún no está generada aquí).
 */
class EnviaTrackingEvent extends Model
{
    public const WEBHOOK = 'webhook';

    public const POLL = 'consulta';

    public const APPLIED = 'applied';

    public const OLD = 'old';

    public const REVIEW = 'review';

    public const UNMATCHED = 'unmatched';

    protected $fillable = [
        'event_key',
        'envia_shipment_id',
        'tracking_number',
        'source',
        'status',
        'status_description',
        'location',
        'occurred_at',
        'result',
        'note',
        'payload',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'payload' => 'array',
    ];

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(EnviaShipment::class, 'envia_shipment_id');
    }
}
