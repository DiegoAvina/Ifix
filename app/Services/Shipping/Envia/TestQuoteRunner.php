<?php

namespace App\Services\Shipping\Envia;

use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Services\Shipping\ShippingRateCalculator;
use InvalidArgumentException;
use Lunar\Models\ProductVariant;

/**
 * Cotización de prueba con datos estimados, SOLO en el sandbox de Envia y
 * sin pedido: un escenario (SKUs + cantidades + C.P. de destino) pasa por
 * las mismas piezas que un pedido real:
 *
 *   OrderPackageWeight (peso y medidas) → BoxSelector (cajas reales y
 *   SIMULADAS) → EnviaRateService (cotización) → CarrierSelector (criterio)
 *
 * y además calcula lo que el checkout le cobraría al cliente por ese
 * paquete (ShippingRateCalculator, solo lectura) para ver el margen.
 *
 * La cotización queda en envia_quotes con purpose "test": nunca aparece
 * entre las cotizaciones de un pedido ni permite comprar una guía.
 */
class TestQuoteRunner
{
    public const READY = 'listo_para_cotizacion_de_prueba';

    public const NOT_READY = 'faltan_datos';

    public function __construct(
        private EnviaClient $envia,
        private OrderPackageWeight $weights,
        private BoxSelector $boxes,
        private EnviaRateService $rates,
        private CarrierSelector $carriers,
        private ShippingRateCalculator $checkout,
    ) {}

    /**
     * Solo se permite contra el sandbox y con token.
     */
    public function ensureSandbox(): void
    {
        if (! $this->envia->isSandbox()) {
            throw new InvalidArgumentException('Las cotizaciones de prueba solo se hacen en el sandbox de Envia. ENVIA_BASE_URL apunta a producción.');
        }

        if (! $this->envia->isConfigured()) {
            throw new InvalidArgumentException('Falta el token de Envia (ENVIA_TOKEN).');
        }
    }

    /**
     * @param  array<string, int>  $items  SKU => cantidad
     * @return array{
     *     readiness: string,
     *     reasons: array<int, string>,
     *     products: ?array,
     *     box: ?array,
     *     quote: ?EnviaQuote,
     *     selection: ?array,
     *     checkout: ?array
     * }
     */
    public function run(array $items, string $postcode, ?string $strategy = null, ?string $label = null): array
    {
        $this->ensureSandbox();

        $variants = ProductVariant::query()->with('product')->whereIn('sku', array_keys($items))->get()->keyBy('sku');
        $unknown = array_values(array_diff(array_keys($items), $variants->keys()->all()));

        $result = ['readiness' => self::NOT_READY, 'reasons' => [], 'products' => null, 'box' => null, 'quote' => null, 'selection' => null, 'checkout' => null];

        if ($unknown !== []) {
            $result['reasons'][] = 'SKU no encontrados: '.implode(', ', $unknown).'.';

            return $result;
        }

        $lines = collect($items)->map(fn (int $quantity, string $sku) => [
            'variant' => $variants[$sku],
            'quantity' => max(1, $quantity),
            'name' => (string) ($variants[$sku]->product?->translateAttribute('name') ?: $sku),
        ])->values();

        $products = $this->weights->forItems($lines);
        $result['products'] = $products;

        // Una prueba también necesita pesos con unidad válida: no se inventan.
        if ($products['missing'] !== []) {
            $result['reasons'][] = 'Sin peso capturado: '.OrderPackageWeight::names($products['missing']).'.';
        }
        if ($products['invalid'] !== []) {
            $result['reasons'][] = 'Unidad de peso inválida: '.OrderPackageWeight::invalidList($products['invalid']).'.';
        }

        $boxChoice = $this->boxes->select($products['kg'], allowSimulated: true, size: $products['size']);
        $result['box'] = ['selected' => $boxChoice['box']?->label(), 'simulated' => (bool) $boxChoice['box']?->is_test, 'considered' => $boxChoice['considered']];

        if ($boxChoice['box'] === null) {
            $result['reasons'][] = $boxChoice['reason'];
        }

        if ($result['reasons'] !== []) {
            return $result;
        }

        $result['readiness'] = self::READY;
        $box = $boxChoice['box'];
        $packageKg = round($products['kg'] + $box->weight_kg, 3);

        // Lo que cobraría el checkout por estos productos a ese C.P. (solo lectura).
        $subtotal = round($lines->sum(fn ($line) => $this->unitPrice($line['variant']) * $line['quantity']), 2);
        $charge = $this->checkout->quote($postcode, $subtotal, $products['kg']);
        $result['checkout'] = [
            'subtotal' => $subtotal,
            'products_kg' => $products['kg'],
            'zone' => $charge->zoneName,
            'charge' => $charge->total,
            'free_shipping' => $charge->freeShipping,
        ];

        $quote = $this->rates->quoteRequest(new PackageRequest(
            purpose: EnviaQuote::PURPOSE_TEST,
            order: null,
            postcode: $postcode,
            capturedCity: null,
            products: $products,
            box: $box,
            weightKg: $packageKg,
            customerPaid: $charge->total,
            scenario: [
                'label' => $label,
                'postcode' => $postcode,
                'items' => $lines->map(fn ($line) => ['sku' => $line['variant']->sku, 'name' => $line['name'], 'quantity' => $line['quantity']])->all(),
            ],
        ));

        // El criterio del panel, o el que se pida para esta prueba (sin guardarlo).
        $settings = clone EnviaSetting::current();
        if ($strategy !== null) {
            if (! array_key_exists($strategy, EnviaSetting::STRATEGIES)) {
                throw new InvalidArgumentException('Criterio desconocido: '.$strategy.'. Usa: '.implode(', ', array_keys(EnviaSetting::STRATEGIES)).'.');
            }
            $settings->selection_strategy = $strategy;
        }

        $choice = $this->carriers->select($quote, $settings);
        $chosen = $choice['option'];

        $decision = [
            'readiness' => self::READY,
            'box' => $box->label(),
            'box_simulated' => (bool) $box->is_test,
            'boxes' => $boxChoice['considered'],
            'products_kg' => $products['kg'],
            'products_size' => $products['size'],
            'estimated_weights' => $products['estimated'],
            'package_kg' => $packageKg,
            'strategy' => $choice['strategy'],
            'selected_index' => $choice['index'],
            'selected_option' => $chosen,
            'reason' => $choice['reason'],
            'candidates' => $choice['candidates'],
            'excluded' => $choice['excluded'],
            'checkout' => $result['checkout'],
            'costs' => $chosen ? [
                'envia' => (float) $chosen['totalPrice'],
                'handling' => $quote->handling_cost,
                'real_cost' => $quote->realCost($chosen),
                'checkout_charge' => $charge->total,
                'margin' => $quote->margin($chosen),
            ] : null,
        ];

        $quote->forceFill(['decision' => $decision])->save();

        $result['quote'] = $quote;
        $result['selection'] = $decision;

        return $result;
    }

    private function unitPrice(ProductVariant $variant): float
    {
        $price = $variant->basePrices()->where('min_quantity', 1)->first()?->price;

        return $price ? (float) $price->decimal() : 0.0;
    }
}
