<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\ShippingBox;
use Lunar\Models\Order;

/**
 * Lo que se cotiza con Envia: destino, productos (peso por pieza y su
 * confianza), caja y peso del paquete. Sale de un pedido real
 * (purpose "order") o de un escenario de prueba sin pedido (purpose
 * "test": SKUs + C.P.). El cotizador es el mismo para los dos.
 */
final readonly class PackageRequest
{
    /**
     * @param  array  $products  resultado de OrderPackageWeight (kg, missing, invalid, estimated…)
     * @param  ?array  $scenario  solo pruebas: {label, items: [{sku, name, quantity}], postcode}
     */
    public function __construct(
        public string $purpose,
        public ?Order $order,
        public string $postcode,
        public ?string $capturedCity,
        public array $products,
        public ShippingBox $box,
        public float $weightKg,
        public float $customerPaid,
        public ?array $scenario = null,
    ) {}

    public function isTest(): bool
    {
        return $this->purpose === EnviaQuote::PURPOSE_TEST;
    }

    public function trust(): string
    {
        return PackageTrust::of($this->products, $this->box);
    }
}
