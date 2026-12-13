<?php

namespace App\Services\Shipping\Envia;

use App\Exceptions\Shipping\EnviaException;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\ShippingBox;
use App\Models\Shipping\ShippingSetting;
use InvalidArgumentException;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;

/**
 * Cotiza el envío de un pedido con las paqueterías configuradas (en
 * paralelo, una petición por paquetería) y guarda la cotización en el
 * historial. Solo consulta precios: no genera guías ni gasta saldo.
 *
 * Cuerpo de /ship/rate/ según docs.envia.com/reference/shipping-rates:
 * origin/destination {postalCode, city, state, country}, packages[] {type,
 * content, amount, weight, weightUnit, lengthUnit, dimensions}, shipment
 * {carrier, type}, settings {currency}.
 *
 * Lanza InvalidArgumentException con un mensaje para el personal cuando
 * faltan datos (paqueterías, caja, C.P.), y EnviaException si Envia falla
 * por completo (sin token, token rechazado).
 */
class EnviaRateService
{
    public function __construct(
        private EnviaClient $envia,
        private EnviaAddressResolver $addresses,
        private OrderPackageWeight $weights,
    ) {}

    /**
     * Cotización de un pedido real (panel y preparación automática).
     */
    public function quote(Order $order, ShippingBox $box, float $weightKg, ?Staff $staff = null): EnviaQuote
    {
        return $this->quoteRequest(new PackageRequest(
            purpose: EnviaQuote::PURPOSE_ORDER,
            order: $order,
            postcode: (string) $order->shippingAddress?->postcode,
            capturedCity: $order->shippingAddress?->city,
            products: $this->weights->forOrder($order),
            box: $box,
            weightKg: $weightKg,
            customerPaid: $this->customerPaid($order),
        ), $staff);
    }

    /**
     * Cotiza un paquete (de un pedido o de un escenario de prueba) y lo
     * guarda en el historial con su propósito y la confianza de sus datos.
     * Las de prueba solo se permiten en el sandbox de Envia.
     */
    public function quoteRequest(PackageRequest $request, ?Staff $staff = null): EnviaQuote
    {
        if ($request->isTest() && ! $this->envia->isSandbox()) {
            throw new InvalidArgumentException('Las cotizaciones de prueba solo se hacen en el sandbox de Envia (ENVIA_BASE_URL de pruebas).');
        }

        $settings = EnviaSetting::current();
        $carriers = $settings->carrierList();
        $box = $request->box;
        $weightKg = $request->weightKg;

        if ($carriers === []) {
            throw new InvalidArgumentException('No hay paqueterías para cotizar. Agrégalas en Tienda en línea → Envia.');
        }

        if ($weightKg < 0.01) {
            throw new InvalidArgumentException('El peso del paquete debe ser mayor a 0.');
        }

        $origin = $this->origin($settings);
        $destination = $this->destination($request);

        $products = $request->products;
        $warnings = array_values(array_filter([
            ...$this->weights->warnings($products),
            $box->is_test ? "Caja SIMULADA ({$box->name}): medidas supuestas, solo para pruebas; no permite comprar guías." : null,
            $weightKg + 0.0005 < $products['kg'] + $box->weight_kg
                ? sprintf('El peso cotizado (%s kg) es menor que productos + caja (%s kg).', $this->kg($weightKg), $this->kg($products['kg'] + $box->weight_kg))
                : null,
            $box->max_weight_kg && $weightKg > $box->max_weight_kg
                ? sprintf('El paquete pesa más que el máximo de la caja "%s" (%s kg).', $box->name, $this->kg($box->max_weight_kg))
                : null,
        ]));

        $payloads = collect($carriers)->mapWithKeys(fn (string $carrier) => [$carrier => [
            'origin' => $this->addressPayload($origin),
            'destination' => $this->addressPayload($destination),
            'packages' => [[
                'type' => 'box',
                'content' => $settings->package_content ?: 'Productos para detallado automotriz',
                'amount' => 1,
                'weight' => round($weightKg, 3),
                'weightUnit' => 'KG',
                'lengthUnit' => 'CM',
                'dimensions' => [
                    'length' => $box->length_cm,
                    'width' => $box->width_cm,
                    'height' => $box->height_cm,
                ],
            ]],
            'shipment' => ['carrier' => $carrier, 'type' => 1],
            'settings' => ['currency' => config('envia.currency')],
        ]])->all();

        [$options, $errors] = $this->collect($this->envia->rateMany($payloads), $settings);

        return EnviaQuote::query()->create([
            'order_id' => $request->order?->id,
            'purpose' => $request->purpose,
            'data_trust' => $request->trust(),
            'scenario' => $request->scenario,
            'staff_id' => $staff?->id,
            'shipping_box_id' => $box->id,
            'box' => $box->snapshot(),
            'weight_kg' => round($weightKg, 3),
            'products_weight_kg' => $products['kg'],
            'warnings' => $warnings,
            'origin' => $origin,
            'destination' => $destination,
            'customer_paid' => $request->customerPaid,
            'handling_cost' => (float) $settings->handling_cost,
            'options' => $options,
            'carrier_errors' => $errors,
            'cheapest_price' => $options[0]['totalPrice'] ?? null,
            'sandbox' => $this->envia->isSandbox(),
        ]);
    }

    /**
     * Opciones válidas ordenadas por precio y errores por paquetería.
     *
     * @return array{0: array<int, array>, 1: array<string, string>}
     */
    private function collect(array $results, EnviaSetting $settings): array
    {
        $options = [];
        $errors = [];

        foreach ($results as $carrier => $result) {
            if ($result instanceof EnviaException) {
                $errors[$carrier] = $result->getMessage();

                continue;
            }

            $seen = [];
            $incomplete = 0;

            foreach ($result as $option) {
                // Sin precio o sin servicio no se puede mostrar ni comprar.
                if (! is_array($option) || ! is_numeric($option['totalPrice'] ?? null) || blank($option['service'] ?? null)) {
                    $incomplete++;

                    continue;
                }

                // Envia puede repetir un servicio con otro precio; la guía compra
                // el primero que coincida, así que se conserva ese.
                $service = (string) ($option['service'] ?? '');
                if (isset($seen[$service])) {
                    continue;
                }
                $seen[$service] = true;

                $options[] = [
                    'carrier' => (string) ($option['carrier'] ?? $carrier),
                    'carrierDescription' => (string) ($option['carrierDescription'] ?? $option['carrier'] ?? $carrier),
                    'service' => $service,
                    'serviceDescription' => (string) ($option['serviceDescription'] ?? $service),
                    'deliveryEstimate' => is_string($option['deliveryEstimate'] ?? null) ? $option['deliveryEstimate'] : null,
                    'deliveryDate' => is_string($option['deliveryDate']['date'] ?? null) ? $option['deliveryDate']['date'] : null,
                    'totalPrice' => round((float) $option['totalPrice'], 2),
                    'currency' => (string) ($option['currency'] ?? config('envia.currency')),
                    'serviceId' => is_numeric($option['serviceId'] ?? null) ? (int) $option['serviceId'] : null,
                    // P. ej. "Door - Branch": a domicilio u ocurre (sucursal).
                    'dropOff' => is_string($option['dropOffDescription'] ?? null) ? $option['dropOffDescription'] : null,
                    // Código de Envia: 0 puerta a puerta, 1 sucursal de origen (IFIX lleva
                    // el paquete), 2 sucursal de destino (el cliente recoge), 3 ambas.
                    'dropOffType' => is_int($option['dropOff'] ?? null) || (is_string($option['dropOff'] ?? null) && ctype_digit($option['dropOff'])) ? (int) $option['dropOff'] : null,
                    // Peso que cobra la paquetería según Envia (declarado o volumétrico):
                    // Envia aplica el divisor de cada servicio; aquí no se recalcula.
                    'billedWeight' => is_numeric($option['packageDetails']['totalWeight'] ?? null) ? (float) $option['packageDetails']['totalWeight'] : null,
                    'billedWeightType' => is_string($option['packageDetails']['details'][0]['appliedWeightType'] ?? null) ? $option['packageDetails']['details'][0]['appliedWeightType'] : null,
                    // La cotización no marca los servicios que no dejan comprar guía (1172).
                    'quoteOnly' => $settings->isQuoteOnly((string) ($option['carrier'] ?? $carrier), $service),
                ];
            }

            if ($seen === []) {
                $errors[$carrier] = $incomplete > 0
                    ? 'Envia respondió sin precio o sin servicio (respuesta incompleta).'
                    : 'Sin cobertura o sin servicios para este paquete y destino.';
            }
        }

        // Si todas fallaron por el token, no tiene caso guardar el intento.
        $exceptions = array_filter($results, fn ($result) => $result instanceof EnviaException);
        if ($options === [] && $exceptions !== [] && count($exceptions) === count($results)
            && collect($exceptions)->every(fn (EnviaException $e) => $e->reason === EnviaException::UNAUTHORIZED)) {
            throw reset($exceptions);
        }

        usort($options, fn (array $a, array $b) => $a['totalPrice'] <=> $b['totalPrice']);

        return [$options, $errors];
    }

    /**
     * Origen: C.P. del remitente (o el de Ajustes de envío). Ciudad y estado
     * oficiales del C.P. (como el destino); los capturados en el panel solo
     * se usan si Envia no reconoce el C.P.
     */
    private function origin(EnviaSetting $settings): array
    {
        $postcode = $settings->sender_postcode ?: ShippingSetting::current()->origin_postcode;
        $place = $this->addresses->place($postcode);

        if (! $place && (blank($settings->sender_city) || blank($settings->sender_state))) {
            throw new InvalidArgumentException("Envia no reconoce el C.P. de origen ({$postcode}). Revísalo en Tienda en línea → Envia.");
        }

        return [
            'postcode' => preg_replace('/\D/', '', (string) $postcode),
            'city' => $place['city'] ?? $settings->sender_city,
            'state' => strtoupper($place['state'] ?? $settings->sender_state),
        ];
    }

    /**
     * Destino: C.P. de la dirección de envío del pedido (o del escenario de
     * prueba); ciudad y estado oficiales de Envia (la dirección capturada
     * puede traerlos mal).
     */
    private function destination(PackageRequest $request): array
    {
        $postcode = preg_replace('/\D/', '', $request->postcode);

        if (strlen($postcode) !== 5) {
            throw new InvalidArgumentException($request->isTest()
                ? 'El C.P. de destino de la prueba debe tener 5 dígitos.'
                : 'El pedido no tiene una dirección de envío con código postal de 5 dígitos.');
        }

        $place = $this->addresses->place($postcode);

        if (! $place) {
            throw new InvalidArgumentException("Envia no reconoce el C.P. de destino ({$postcode}).".($request->isTest() ? '' : ' Corrige la dirección del pedido.'));
        }

        return [
            'postcode' => $postcode,
            'city' => $place['city'],
            'state' => $place['state'],
            'captured_city' => (string) $request->capturedCity,
            'districts' => $place['districts'],
        ];
    }

    private function addressPayload(array $place): array
    {
        return [
            'postalCode' => $place['postcode'],
            'city' => $place['city'],
            'state' => $place['state'],
            'country' => config('envia.country'),
        ];
    }

    private function customerPaid(Order $order): float
    {
        $total = $order->shipping_total;

        return round(is_object($total) && method_exists($total, 'decimal') ? (float) $total->decimal() : ((int) $total) / 100, 2);
    }

    private function kg(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
