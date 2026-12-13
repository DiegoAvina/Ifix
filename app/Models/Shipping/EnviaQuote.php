<?php

namespace App\Models\Shipping;

use App\Services\Shipping\Envia\PackageTrust;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;

/**
 * Cotización de Envia guardada (historial por pedido). Cada opción de
 * "options" es una paquetería + servicio con su precio y tiempo:
 * {carrier, carrierDescription, service, serviceDescription,
 *  deliveryEstimate, deliveryDate, totalPrice, currency}.
 *
 * purpose: "order" (cotización de un pedido) o "test" (cotización de
 * prueba en sandbox, sin pedido, con datos estimados y/o caja simulada).
 * Solo una cotización "order" con datos verificados y caja real sirve
 * para comprar una guía (labelBlocker()).
 */
class EnviaQuote extends Model
{
    public const PURPOSE_ORDER = 'order';

    public const PURPOSE_TEST = 'test';

    protected $fillable = [
        'order_id',
        'purpose',
        'data_trust',
        'scenario',
        'decision',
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
        'scenario' => 'array',
        'decision' => 'array',
    ];

    public function isTest(): bool
    {
        return $this->purpose === self::PURPOSE_TEST;
    }

    public function boxIsSimulated(): bool
    {
        return (bool) ($this->box['is_test'] ?? false);
    }

    /**
     * Por qué con esta cotización NO se puede comprar una guía; null si los
     * datos lo permiten. Las guías quedan reservadas a datos verificados.
     */
    public function labelBlocker(): ?string
    {
        return match (true) {
            $this->isTest() => 'Es una cotización de prueba: nunca sirve para comprar una guía.',
            $this->boxIsSimulated() => 'Se cotizó con una caja SIMULADA. Elige una caja real y vuelve a cotizar.',
            $this->data_trust !== PackageTrust::VERIFIED => 'Los datos del paquete no están verificados (pesos o medidas estimados, o faltantes). Solo se generan guías con datos verificados físicamente.',
            default => null,
        };
    }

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
