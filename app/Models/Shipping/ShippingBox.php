<?php

namespace App\Models\Shipping;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Caja de envío con medidas reales (panel: Tienda en línea → Cajas de envío).
 * El personal la elige al cotizar con Envia.
 *
 * is_test = caja SIMULADA (medidas supuestas, para cotizaciones de prueba
 * mientras no hay cajas físicas). La operación real nunca la elige y una
 * cotización con caja simulada nunca permite comprar una guía.
 */
class ShippingBox extends Model
{
    protected $fillable = [
        'name',
        'length_cm',
        'width_cm',
        'height_cm',
        'weight_kg',
        'max_weight_kg',
        'active',
        'is_test',
        'position',
    ];

    protected $casts = [
        'length_cm' => 'float',
        'width_cm' => 'float',
        'height_cm' => 'float',
        'weight_kg' => 'float',
        'max_weight_kg' => 'float',
        'active' => 'boolean',
        'is_test' => 'boolean',
        'position' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true)->orderBy('position')->orderBy('name');
    }

    /**
     * Solo cajas reales (las únicas que usa la operación).
     */
    public function scopeReal(Builder $query): Builder
    {
        return $query->where('is_test', false);
    }

    /**
     * Nombre para mostrar: las simuladas siempre con "SIMULADA ·" delante.
     */
    public function displayName(): string
    {
        return ($this->is_test ? 'SIMULADA · ' : '').$this->name;
    }

    /**
     * "Mediana · 30 × 20 × 15 cm · 0.25 kg"
     */
    public function label(): string
    {
        $number = fn (float $value) => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return sprintf(
            '%s · %s × %s × %s cm · %s kg',
            $this->displayName(),
            $number($this->length_cm),
            $number($this->width_cm),
            $number($this->height_cm),
            $number($this->weight_kg),
        );
    }

    /**
     * Datos de la caja que se guardan con cada cotización.
     *
     * @return array{id: int, name: string, length_cm: float, width_cm: float, height_cm: float, weight_kg: float, is_test: bool}
     */
    public function snapshot(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'length_cm' => $this->length_cm,
            'width_cm' => $this->width_cm,
            'height_cm' => $this->height_cm,
            'weight_kg' => $this->weight_kg,
            'is_test' => (bool) $this->is_test,
        ];
    }
}
