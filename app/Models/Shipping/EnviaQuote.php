<?php

namespace App\Models\Shipping;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;

/**
 * Cotización de Envia guardada (historial por pedido). Cada opción de
 * "options" es una paquetería + servicio con su precio y tiempo:
 * {carrier, carrierDescription, service, serviceDescription,
 *  deliveryEstimate, deliveryDate, totalPrice, currency}.
 */
class EnviaQuote extends Model
{
    protected $fillable = [
        'order_id',
        'staff_id',
        'shipping_box_id',
        'box',
        'weight_kg',
        'products_weight_kg',
        'warnings',
        'origin',
        'destination',
        'customer_paid',
        'handling_cost',
        'options',
        'carrier_errors',
        'cheapest_price',
        'sandbox',
    ];

    protected $casts = [
        'box' => 'array',
        'weight_kg' => 'float',
        'products_weight_kg' => 'float',
        'warnings' => 'array',
        'origin' => 'array',
        'destination' => 'array',
        'customer_paid' => 'float',
        'handling_cost' => 'float',
        'options' => 'array',
        'carrier_errors' => 'array',
        'cheapest_price' => 'float',
        'sandbox' => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * Costo real de una opción: lo que cobra Envia + el costo de manejo.
     */
    public function realCost(array $option): float
    {
        return round((float) ($option['totalPrice'] ?? 0) + $this->handling_cost, 2);
    }

    /**
     * Lo que pagó el cliente de envío menos el costo real.
     * Positivo = el envío deja margen; negativo = la tienda pone la diferencia.
     */
    public function margin(array $option): float
    {
        return round($this->customer_paid - $this->realCost($option), 2);
    }
}
