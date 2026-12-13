<?php

namespace App\Models\Shipping;

use App\Services\Shipping\Envia\ServiceModality;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Configuración de Envia (una sola fila): remitente, paqueterías a cotizar,
 * contenido del paquete y costo de manejo. Panel: Tienda en línea → Envia.
 * El token y los hosts van en el .env (config/envia.php), nunca aquí.
 */
class EnviaSetting extends Model
{
    private const CACHE_KEY = 'envia.settings';

    /**
     * Campos del remitente que Envia exige para generar una guía
     * (docs.envia.com/reference/create-shipping-label).
     */
    /**
     * Criterios para elegir la paquetería automáticamente (etapa 5).
     */
    public const STRATEGIES = [
        'cheapest' => 'Menor precio',
        'fastest' => 'Menor tiempo de entrega',
        'balanced' => 'Equilibrio precio / tiempo',
    ];

    public const SENDER_REQUIRED_FOR_LABELS = [
        'sender_name' => 'Nombre',
        'sender_phone' => 'Teléfono',
        'sender_email' => 'Correo',
        'sender_street' => 'Calle',
        'sender_number' => 'Número',
        'sender_district' => 'Colonia',
        'sender_city' => 'Ciudad',
        'sender_state' => 'Estado',
        'sender_postcode' => 'Código postal',
    ];

    protected $fillable = [
        'sender_name',
        'sender_company',
        'sender_email',
        'sender_phone',
        'sender_street',
        'sender_number',
        'sender_district',
        'sender_city',
        'sender_state',
        'sender_postcode',
        'sender_reference',
        'carriers',
        'quote_only_services',
        'package_content',
        'handling_cost',
        'auto_prepare',
        'selection_strategy',
        'excluded_services',
        'exclude_branch_delivery',
        'exclude_branch_pickup',
        'branch_required_services',
        'max_label_price',
    ];

    protected $casts = [
        'carriers' => 'array',
        'quote_only_services' => 'array',
        'handling_cost' => 'float',
        'auto_prepare' => 'boolean',
        'excluded_services' => 'array',
        'exclude_branch_delivery' => 'boolean',
        'exclude_branch_pickup' => 'boolean',
        'branch_required_services' => 'array',
        'max_label_price' => 'float',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    public static function current(): self
    {
        try {
            // Atributos crudos en caché, no el modelo (ver ShippingSetting).
            $attributes = Cache::rememberForever(self::CACHE_KEY, fn () => static::query()->first()?->getAttributes());

            // Copia guardada antes de una migración que agregó columnas: le
            // faltarían (y se leerían como null, p. ej. exclude_branch_delivery
            // apagado). Se vuelve a leer de la base.
            if ($attributes && array_diff((new static)->getFillable(), array_keys($attributes)) !== []) {
                Cache::forget(self::CACHE_KEY);
                $attributes = Cache::rememberForever(self::CACHE_KEY, fn () => static::query()->first()?->getAttributes());
            }
        } catch (QueryException) {
            $attributes = null;
        }

        if ($attributes) {
            return (new static)->newFromBuilder($attributes);
        }

        return new static([
            'carriers' => [],
            'package_content' => 'Productos para detallado automotriz',
            'handling_cost' => 0,
            'auto_prepare' => true,
            'selection_strategy' => 'cheapest',
            'excluded_services' => [],
            'exclude_branch_delivery' => true,
            'exclude_branch_pickup' => true,
            'max_label_price' => null,
        ]);
    }

    /**
     * Paqueterías a cotizar, sin repetir ni vacías, tal como las nombra Envia.
     *
     * @return string[]
     */
    public function carrierList(): array
    {
        return collect($this->carriers ?? [])
            ->map(fn ($carrier) => trim((string) $carrier))
            ->filter()
            // Envia distingue mayúsculas (amPm, noventa9Minutos): se conserva el identificador.
            ->unique(fn (string $carrier) => strtolower($carrier))
            ->values()
            ->all();
    }

    /**
     * Servicios que Envia cotiza pero no deja comprar (código 1172). Envia
     * no los marca en la cotización; la documentación nombra uno ("Estafeta
     * `ground` is one") y los demás se registran cuando Envia los rechaza.
     */
    public const DOCUMENTED_QUOTE_ONLY = ['estafeta:ground'];

    public function isQuoteOnly(string $carrier, string $service): bool
    {
        $key = strtolower($carrier.':'.$service);

        return in_array($key, self::DOCUMENTED_QUOTE_ONLY, true)
            || in_array($key, array_map('strtolower', $this->quote_only_services ?? []), true);
    }

    /**
     * Registra un servicio que Envia rechazó con 1172.
     */
    public static function rememberQuoteOnly(string $carrier, string $service): void
    {
        $setting = static::query()->firstOrNew();
        $key = strtolower($carrier.':'.$service);
        $list = $setting->quote_only_services ?? [];

        if (! in_array($key, $list, true)) {
            $list[] = $key;
            $setting->quote_only_services = $list;
            $setting->save();
        }
    }

    /**
     * IFIX tiene una sucursal de origen configurada para servicios
     * "Sucursal a puerta". Todavía no existe esa configuración (cómo se
     * indica la sucursal a Envia está pendiente de investigar en su
     * documentación): mientras devuelva false, esos servicios no se compran
     * aunque se apague exclude_branch_pickup.
     */
    public function hasOriginBranch(): bool
    {
        return false;
    }

    /**
     * Envia rechazó este servicio por falta de sucursal de origen (1127).
     * Solo la combinación paquetería:servicio, nunca la paquetería completa.
     */
    public function requiresOriginBranch(string $carrier, string $service): bool
    {
        return in_array(strtolower($carrier.':'.$service), array_map('strtolower', $this->branch_required_services ?? []), true);
    }

    /**
     * Registra un servicio que Envia rechazó por falta de sucursal de origen.
     */
    public static function rememberBranchRequired(string $carrier, string $service): void
    {
        $setting = static::query()->firstOrNew();
        $key = strtolower($carrier.':'.$service);
        $list = $setting->branch_required_services ?? [];

        if (! in_array($key, $list, true)) {
            $list[] = $key;
            $setting->branch_required_services = $list;
            $setting->save();
        }
    }

    /**
     * Motivo por el que no se puede comprar una opción que exige llevar el
     * paquete a una sucursal (o que Envia rechazó por eso), o null.
     */
    public function branchPickupBlocker(array $option): ?string
    {
        $needsBranch = ServiceModality::picksUpAtBranch($option)
            || $this->requiresOriginBranch((string) ($option['carrier'] ?? ''), (string) ($option['service'] ?? ''));

        return match (true) {
            ! $needsBranch => null,
            ! $this->hasOriginBranch() => 'Requiere llevar el paquete a una sucursal y IFIX no tiene sucursal de origen configurada.',
            $this->exclude_branch_pickup => 'Requiere llevar el paquete a una sucursal (excluido en el panel).',
            default => null,
        };
    }

    /**
     * Datos del remitente que faltan para poder generar guías.
     *
     * @return string[] Etiquetas en español.
     */
    public function missingSenderFields(): array
    {
        return collect(self::SENDER_REQUIRED_FOR_LABELS)
            ->filter(fn (string $label, string $field) => blank($this->{$field}))
            ->values()
            ->all();
    }
}
