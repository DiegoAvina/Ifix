<?php

namespace App\Services\Shipping\Envia;

use App\Filament\Pages\EnviaSettingsPage;
use App\Filament\Resources\ShippingBoxResource;
use App\Filament\Support\StaffAccess;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Services\Shipping\CartWeightCalculator;
use App\Services\Shipping\ProductWeightCatalog;
use Lunar\Admin\Filament\Resources\ProductResource;
use Lunar\Admin\Filament\Resources\ProductVariantResource;
use Lunar\Models\Order;
use Lunar\Models\ProductVariant;
use Throwable;

/**
 * Botones "a dónde ir a corregirlo" para los avisos de envío de un pedido.
 *
 * No interpreta el texto de los avisos: revisa el estado ACTUAL del pedido
 * (pesos de cada producto, cajas, configuración de Envia) y devuelve un
 * enlace por cada cosa que hoy falta, a la página exacta del panel. Solo
 * los que el personal puede abrir. Lo que vive en el .env del servidor no
 * tiene página: se queda como texto.
 */
class ShippingFixLinks
{
    public function __construct(
        private readonly OrderPackageWeight $weights,
        private readonly ProductWeightCatalog $catalog,
        private readonly BoxSelector $boxes,
    ) {}

    /**
     * @param  string[]  $messages  Avisos que se muestran junto a los botones (para la configuración).
     * @return array<int, array{label: string, url: string}>
     */
    public function forOrder(Order $order, array $messages = [], ?EnviaQuote $quote = null): array
    {
        try {
            return collect([
                ...$this->productLinks($order),
                ...$this->boxLinks($order, $quote),
                ...$this->settingsLinks($messages),
            ])->unique('url')->values()->all();
        } catch (Throwable) {
            // Un enlace que no se pudo armar nunca debe romper la página del pedido.
            return [];
        }
    }

    /**
     * Producto sin peso, con unidad inválida o con peso estimado → su página "Envío".
     */
    private function productLinks(Order $order): array
    {
        if (! StaffAccess::any('catalog:manage-products')) {
            return [];
        }

        $lines = $order->lines->where('type', 'physical')->values();
        $lines->loadMissing('purchasable.product');
        $links = [];

        foreach ($lines as $line) {
            $variant = $line->purchasable;

            if (! $variant instanceof ProductVariant) {
                continue;
            }

            $status = CartWeightCalculator::variantWeight($variant)['status'];
            $name = (string) ($line->description ?: 'Producto');

            $label = match (true) {
                $status === CartWeightCalculator::MISSING => "Capturar peso: {$name}",
                $status === CartWeightCalculator::INVALID_UNIT => "Corregir unidad de peso: {$name}",
                (bool) $this->catalog->unverified($variant) => "Verificar peso y medidas: {$name}",
                default => null,
            };

            if ($label) {
                $links[] = ['label' => $label, 'url' => self::shippingUrl($variant)];
            }
        }

        return $links;
    }

    /**
     * Ninguna caja real sirve, o la cotización usó una caja SIMULADA → Cajas de envío.
     */
    private function boxLinks(Order $order, ?EnviaQuote $quote): array
    {
        if (! StaffAccess::any('settings', 'sales:manage-orders')) {
            return [];
        }

        $weight = $this->weights->forOrder($order);
        $noRealBox = $this->boxes->select($weight['kg'], allowSimulated: false, size: $weight['size'])['box'] === null;

        return $noRealBox || $quote?->boxIsSimulated()
            ? [['label' => 'Revisar cajas de envío', 'url' => ShippingBoxResource::getUrl('index')]]
            : [];
    }

    /**
     * Faltan datos del remitente, paqueterías o sucursal → Tienda en línea → Envia.
     */
    private function settingsLinks(array $messages): array
    {
        if (! StaffAccess::any('settings')) {
            return [];
        }

        $settings = EnviaSetting::current();
        $mentioned = collect($messages)->contains(fn ($m) => str_contains((string) $m, 'Tienda en línea → Envia'));

        return $mentioned || $settings->missingSenderFields() !== [] || $settings->carrierList() === []
            ? [['label' => 'Abrir configuración de Envia', 'url' => EnviaSettingsPage::getUrl()]]
            : [];
    }

    /**
     * "Envío" del producto si tiene una sola variante; si no, el de la variante.
     */
    public static function shippingUrl(ProductVariant $variant): string
    {
        $product = $variant->product;

        return $product && $product->variants()->withTrashed()->count() === 1
            ? ProductResource::getUrl('shipping', ['record' => $product])
            : ProductVariantResource::getUrl('shipping', ['record' => $variant]);
    }
}
