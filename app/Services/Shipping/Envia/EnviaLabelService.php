<?php

namespace App\Services\Shipping\Envia;

use App\Exceptions\Shipping\EnviaException;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\EnviaShipment;
use App\Models\Shipping\ShippingSetting;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Order;
use Throwable;

/**
 * Compra de guías con Envia a partir de una cotización guardada.
 *
 * Protección contra duplicados (una guía comprada dos veces se cobra dos
 * veces y Envia no ofrece llave de idempotencia):
 *  1. Candado por pedido (Cache::lock) mientras dura la compra.
 *  2. Índice único en envia_shipments.active_order_id: la base de datos
 *     rechaza una segunda guía activa aunque el candado fallara.
 *  3. Nunca se reintenta. Si Envia no contesta o contesta algo
 *     incompleto, la guía queda "por verificar" y bloquea nuevos intentos
 *     hasta que el personal la verifica (búsqueda en Envia), como indica
 *     docs.envia.com/docs/errors-shipping-api.
 *
 * Solo sandbox por ahora (EnviaClient lo exige). Cuerpo de /ship/generate/
 * según docs.envia.com/reference/create-shipping-label.
 */
class EnviaLabelService
{
    private const LOCK_SECONDS = 120;

    /**
     * Minutos que vale una búsqueda de verificación para resolver un intento.
     */
    private const VERIFICATION_VALID_MINUTES = 30;

    public function __construct(private EnviaClient $envia) {}

    // ── Estado ─────────────────────────────────────────────────────────

    public function activeShipment(Order $order): ?EnviaShipment
    {
        return EnviaShipment::query()->where('order_id', $order->id)->active()->latest('id')->first();
    }

    /**
     * Motivos por los que hoy no se puede comprar una guía para el pedido
     * (vacío = se puede). Para mostrarlos en el panel antes de confirmar.
     *
     * @return string[]
     */
    public function blockers(Order $order): array
    {
        $blockers = [];

        if (! $this->envia->isConfigured()) {
            $blockers[] = 'Falta el token de Envia (ENVIA_TOKEN en el .env).';
        }

        if (! config('envia.labels_enabled')) {
            $blockers[] = 'La generación de guías está desactivada (ENVIA_LABELS_ENABLED=false).';
        }

        if (! $this->envia->isSandbox()) {
            $blockers[] = 'Por ahora las guías solo se generan en el ambiente de pruebas (sandbox).';
        }

        if ($missing = EnviaSetting::current()->missingSenderFields()) {
            $blockers[] = 'Faltan datos del remitente en Tienda en línea → Envia: '.implode(', ', $missing).'.';
        }

        if ($active = $this->activeShipment($order)) {
            $blockers[] = $active->isGenerated()
                ? "El pedido ya tiene una guía ({$active->tracking_number})."
                : 'Hay un intento de guía sin confirmar: verifícalo en Envia antes de intentar otro.';
        }

        $latest = $this->latestValidQuote($order);

        if (! $latest) {
            $blockers[] = 'No hay una cotización vigente con precios. Cotiza el envío (vale '.config('envia.quote_valid_hours').' h).';
        } elseif ($blocker = $latest->labelBlocker()) {
            $blockers[] = $blocker;
        }

        return $blockers;
    }

    /**
     * Cotizaciones vigentes del pedido: del mismo ambiente, recientes, con
     * precios y al C.P. actual del pedido. Nunca las de prueba. Que esté
     * vigente no basta para comprar: guard() exige además datos verificados
     * y caja real (EnviaQuote::labelBlocker()).
     *
     * @return Collection<int, EnviaQuote>
     */
    public function validQuotes(Order $order): Collection
    {
        $postcode = $this->orderPostcode($order);

        return EnviaQuote::query()
            ->where('order_id', $order->id)
            ->where('purpose', EnviaQuote::PURPOSE_ORDER)
            ->where('sandbox', $this->envia->isSandbox())
            ->where('created_at', '>=', now()->subHours(config('envia.quote_valid_hours')))
            ->latest('id')
            ->get()
            ->filter(fn (EnviaQuote $quote) => $quote->options !== [] && $quote->options !== null
                && ($quote->destination['postcode'] ?? null) === $postcode)
            ->values();
    }

    public function latestValidQuote(Order $order): ?EnviaQuote
    {
        return $this->validQuotes($order)->first();
    }

    /**
     * Datos del destinatario para el formulario de confirmación, a partir
     * de la dirección de envío del pedido. El checkout guarda "Calle y
     * número" en line_one y "Colonia / referencia" en line_two.
     */
    public function recipientDefaults(Order $order, ?EnviaQuote $quote = null): array
    {
        $address = $order->shippingAddress;
        $lineOne = trim((string) $address?->line_one);
        $street = $lineOne;
        $number = '';

        // "Hacienda la venta 2247" → calle "Hacienda la venta", número "2247".
        if (preg_match('/^(.*?\D)[\s,#]+(?:no\.?\s*|núm\.?\s*)?(\d+[A-Za-z]?(?:\s*[-\/]\s*\w+)?)$/iu', $lineOne, $matches)) {
            $street = trim($matches[1], " ,#\t");
            $number = $matches[2];
        }

        $lineTwo = trim((string) $address?->line_two);
        $districts = $quote?->destination['districts'] ?? [];
        $isDistrict = $lineTwo !== '' && collect($districts)->contains(fn ($d) => mb_strtolower($d) === mb_strtolower($lineTwo));

        return [
            'name' => trim(($address?->first_name ?? '').' '.($address?->last_name ?? '')),
            'company' => (string) $address?->company_name,
            'email' => (string) $address?->contact_email,
            'phone' => (string) $address?->contact_phone,
            'street' => $street,
            'number' => $number,
            'district' => $isDistrict || $districts === [] ? $lineTwo : '',
            'reference' => collect([$isDistrict || $districts === [] ? null : $lineTwo, $address?->line_three, $address?->delivery_instructions])
                ->filter()->implode(' · '),
        ];
    }

    // ── Compra ─────────────────────────────────────────────────────────

    /**
     * Compra la guía de la opción elegida de una cotización. Siempre
     * devuelve el registro del intento (generated, failed o ambiguous);
     * lanza InvalidArgumentException si no se intentó por datos o
     * reglas (en ese caso no se llamó a Envia).
     */
    public function generate(Order $order, EnviaQuote $quote, int $optionIndex, array $recipient, Staff $staff): EnviaShipment
    {
        $this->guard($order, $quote);

        $option = $quote->options[$optionIndex] ?? null;
        if (! is_array($option) || ! is_numeric($option['totalPrice'] ?? null) || blank($option['service'] ?? null)) {
            throw new InvalidArgumentException('Elige una opción de la cotización.');
        }

        if (EnviaSetting::current()->isQuoteOnly((string) $option['carrier'], (string) $option['service'])) {
            throw new InvalidArgumentException('Envia no permite comprar guías de ese servicio (solo cotiza). Elige otra opción.');
        }

        // "Sucursal a puerta" sin sucursal de origen configurada: Envia la
        // rechazaría (1127). Se bloquea antes de llamar a Envia.
        if ($blocker = EnviaSetting::current()->branchPickupBlocker($option)) {
            throw new InvalidArgumentException($blocker.' Elige un servicio puerta a puerta.');
        }

        $settings = EnviaSetting::current();
        $origin = $this->origin($settings, $quote);
        $destination = $this->destination($recipient, $quote);

        // "Sucursal a puerta": IFIX lleva el paquete a su sucursal de origen,
        // que Envia recibe como origin.branchCode (docs.envia.com/docs/drop-off-points).
        $branch = $settings->needsOriginBranch($option) ? $settings->originBranch((string) $option['carrier']) : null;

        if ($branch) {
            $origin['branchCode'] = (string) $branch['code'];
        }
        $reference = (string) ($order->reference ?: 'Pedido '.$order->id);

        $payload = [
            'origin' => $origin,
            'destination' => $destination,
            'packages' => [[
                'type' => 'box',
                'content' => $settings->package_content ?: 'Productos para detallado automotriz',
                'amount' => 1,
                'weight' => round($quote->weight_kg, 3),
                'weightUnit' => 'KG',
                'lengthUnit' => 'CM',
                'dimensions' => [
                    'length' => (float) ($quote->box['length_cm'] ?? 0),
                    'width' => (float) ($quote->box['width_cm'] ?? 0),
                    'height' => (float) ($quote->box['height_cm'] ?? 0),
                ],
            ]],
            'shipment' => [
                'type' => 1,
                'carrier' => (string) $option['carrier'],
                'service' => (string) $option['service'],
                'orderReference' => $reference,
            ],
            'settings' => [
                'printFormat' => config('envia.print_format'),
                'printSize' => config('envia.print_size'),
                'currency' => $option['currency'] ?? config('envia.currency'),
            ],
        ];

        $lock = Cache::lock('envia:label:order:'.$order->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new InvalidArgumentException('Ya se está generando una guía para este pedido. Espera un momento.');
        }

        try {
            $shipment = $this->startAttempt($order, $quote, $option, $origin, $destination, $reference, $staff);

            if ($branch) {
                $shipment->origin_branch = $branch;
                $shipment->addEvent("Entrega en sucursal de origen: {$branch['code']} · {$branch['name']}.");
                $shipment->save();
            }

            try {
                $data = $this->envia->generate($payload);
            } catch (EnviaException $e) {
                return $this->recordFailure($order, $shipment, $e, $staff);
            }

            return $this->recordSuccess($order, $shipment, $data, $staff);
        } finally {
            $lock->release();
        }
    }

    /**
     * Reglas previas a llamar a Envia (sin efectos).
     */
    private function guard(Order $order, EnviaQuote $quote): void
    {
        if ($quote->order_id !== $order->id) {
            throw new InvalidArgumentException('La cotización no pertenece a este pedido.');
        }

        // Prueba, caja SIMULADA o datos no verificados: nunca se compra.
        if ($blocker = $quote->labelBlocker()) {
            throw new InvalidArgumentException($blocker);
        }

        if (! $this->envia->labelsAllowed()) {
            throw new InvalidArgumentException(config('envia.labels_enabled')
                ? 'Por ahora las guías solo se generan en el ambiente de pruebas de Envia (sandbox).'
                : 'La generación de guías está desactivada (ENVIA_LABELS_ENABLED=false).');
        }

        if ($active = $this->activeShipment($order)) {
            throw new InvalidArgumentException($active->isGenerated()
                ? "El pedido ya tiene una guía ({$active->tracking_number}). No se puede comprar otra."
                : 'Hay un intento de guía sin confirmar. Verifícalo en Envia antes de intentar otro.');
        }

        if (! $this->validQuotes($order)->contains('id', $quote->id)) {
            throw new InvalidArgumentException('La cotización ya no es válida (venció, es de otro ambiente o cambió el C.P.). Vuelve a cotizar.');
        }

        if ($missing = EnviaSetting::current()->missingSenderFields()) {
            throw new InvalidArgumentException('Faltan datos del remitente en Tienda en línea → Envia: '.implode(', ', $missing).'.');
        }
    }

    private function startAttempt(Order $order, EnviaQuote $quote, array $option, array $origin, array $destination, string $reference, Staff $staff): EnviaShipment
    {
        $shipment = new EnviaShipment([
            'order_id' => $order->id,
            'active_order_id' => $order->id,
            'envia_quote_id' => $quote->id,
            'staff_id' => $staff->id,
            'status' => EnviaShipment::PENDING,
            'carrier' => (string) $option['carrier'],
            'service' => (string) $option['service'],
            'option' => $option,
            'quoted_price' => (float) $option['totalPrice'],
            'currency' => (string) ($option['currency'] ?? config('envia.currency')),
            'box' => $quote->box,
            'weight_kg' => $quote->weight_kg,
            'origin' => $origin,
            'destination' => $destination,
            'order_reference' => $reference,
            'sandbox' => $this->envia->isSandbox(),
            'requested_at' => now(),
        ]);
        $shipment->addEvent(sprintf(
            'Compra autorizada: %s %s por $%s %s.',
            $option['carrierDescription'] ?? $option['carrier'],
            $option['serviceDescription'] ?? $option['service'],
            number_format((float) $option['totalPrice'], 2),
            $shipment->currency,
        ), $staff);

        try {
            $shipment->save();
        } catch (UniqueConstraintViolationException|QueryException $e) {
            if ($e instanceof UniqueConstraintViolationException || str_contains($e->getMessage(), 'active_order_id')) {
                throw new InvalidArgumentException('El pedido ya tiene una guía activa o en proceso.');
            }

            throw $e;
        }

        return $shipment;
    }

    private function recordFailure(Order $order, EnviaShipment $shipment, EnviaException $e, Staff $staff): EnviaShipment
    {
        if ($e->isQuoteOnlyService()) {
            // Para no volver a ofrecerlo: la cotización no lo marca.
            EnviaSetting::rememberQuoteOnly($shipment->carrier, $shipment->service);
        }

        if ($e->isMissingOriginBranch() && ! $shipment->origin_branch) {
            // Solo este servicio de esta paquetería, no la paquetería completa.
            EnviaSetting::rememberBranchRequired($shipment->carrier, $shipment->service);
        }

        $message = match (true) {
            $e->isInsufficientBalance() => 'Saldo insuficiente en Envia. Recarga saldo y vuelve a intentar.',
            $e->isQuoteOnlyService() => 'Envia indica que ese servicio solo es para cotizar. Elige otra opción.',
            $e->isMissingOriginBranch() && $shipment->origin_branch => 'Envia rechazó la sucursal de origen '.($shipment->origin_branch['code'] ?? '').' para este servicio. Revísala en Tienda en línea → Envia → Sucursales de origen.',
            $e->isMissingOriginBranch() => 'Envia exige una sucursal de origen para ese servicio (hay que llevar el paquete a sucursal) y IFIX no tiene una configurada. Elige un servicio puerta a puerta.',
            default => $e->getMessage(),
        };

        $shipment->fill([
            'status' => $e->ambiguous ? EnviaShipment::AMBIGUOUS : EnviaShipment::FAILED,
            'active_order_id' => $e->ambiguous ? $order->id : null,
            'error_message' => $message,
            'error_code' => $e->apiCode,
            'completed_at' => now(),
        ]);
        $shipment->addEvent($e->ambiguous
            ? 'Sin respuesta clara de Envia: la guía pudo crearse y cobrarse. Queda por verificar.'
            : 'Envia rechazó la guía: '.$message);
        $shipment->save();

        $this->note($order, $staff, $e->ambiguous
            ? 'Envia: intento de guía SIN CONFIRMAR ('.$shipment->carrier.' '.$shipment->service.'). Verificar en Envia antes de reintentar.'
            : 'Envia: no se generó la guía. '.$message);

        return $shipment;
    }

    private function recordSuccess(Order $order, EnviaShipment $shipment, array $data, Staff $staff): EnviaShipment
    {
        $label = $data[0] ?? null;
        $tracking = is_array($label) && is_scalar($label['trackingNumber'] ?? null) ? trim((string) $label['trackingNumber']) : '';

        // Respuesta sin número de guía: no se sabe qué compró Envia.
        if ($tracking === '') {
            return $this->recordFailure($order, $shipment, new EnviaException(
                'Envia respondió sin número de guía. La guía pudo crearse: verifica en Envia antes de reintentar.',
                EnviaException::INVALID_RESPONSE,
                ambiguous: true,
            ), $staff);
        }

        $shipment->fill([
            'status' => EnviaShipment::GENERATED,
            'tracking_number' => $tracking,
            'folio' => is_scalar($label['folio'] ?? null) ? (string) $label['folio'] : null,
            'envia_shipment_id' => is_numeric($label['shipmentId'] ?? null) ? (int) $label['shipmentId'] : null,
            'track_url' => is_string($label['trackUrl'] ?? null) ? $label['trackUrl'] : null,
            'label_url' => is_string($label['label'] ?? null) && str_starts_with($label['label'], 'https://') ? $label['label'] : null,
            'total_price' => is_numeric($label['totalPrice'] ?? null) ? (float) $label['totalPrice'] : null,
            'current_balance' => is_numeric($label['currentBalance'] ?? null) ? (float) $label['currentBalance'] : null,
            'completed_at' => now(),
        ]);
        $shipment->addEvent("Guía generada: {$tracking}.");

        if ($shipment->total_price !== null && abs($shipment->total_price - $shipment->quoted_price) >= 0.01) {
            $shipment->addEvent(sprintf(
                'Envia cobró $%s; la cotización decía $%s.',
                number_format($shipment->total_price, 2),
                number_format($shipment->quoted_price, 2),
            ));
        }

        $shipment->save();

        // Copia privada de la etiqueta (la URL de Envia puede vencer).
        if (is_string($label['label'] ?? null) && ($pdf = $this->pdfFrom($label['label'], $shipment))) {
            $this->storeLabel($shipment, $pdf);
        } else {
            $shipment->addEvent('No se pudo guardar la etiqueta; se intentará al descargarla.');
            $shipment->save();
        }

        $this->note($order, $staff, sprintf(
            'Envia: guía %s generada (%s %s, $%s%s).',
            $tracking,
            $shipment->option['carrierDescription'] ?? $shipment->carrier,
            $shipment->option['serviceDescription'] ?? $shipment->service,
            number_format($shipment->total_price ?? $shipment->quoted_price, 2),
            $shipment->sandbox ? ', pruebas' : '',
        ));

        // Instrucciones a los colaboradores: empacar, etiqueta y a dónde llevarlo.
        app(ShipmentInstructionsNotifier::class)->send($shipment);

        return $shipment;
    }

    // ── Verificación de intentos ambiguos ──────────────────────────────

    /**
     * Busca en Envia los envíos creados alrededor del intento y guarda los
     * candidatos para que el personal decida. No compra ni cancela nada.
     */
    public function verify(EnviaShipment $shipment, ?Staff $staff = null): EnviaShipment
    {
        if (! $shipment->needsVerification()) {
            throw new InvalidArgumentException('Este intento no necesita verificación.');
        }

        $requested = ($shipment->requested_at ?? $shipment->created_at)->copy();

        try {
            $rows = $this->envia->shipments([
                // ±1 día: Envia no documenta la zona horaria de las fechas.
                'date_from' => $requested->copy()->subDay()->toDateString(),
                'date_to' => $requested->copy()->addDay()->toDateString(),
                'limit' => 100,
            ]);
        } catch (EnviaException $e) {
            $shipment->verification = ['searched_at' => now()->toIso8601String(), 'error' => $e->getMessage(), 'candidates' => []];
            $shipment->addEvent('No se pudo buscar en Envia: '.$e->getMessage(), $staff);
            $shipment->save();

            return $shipment;
        }

        $candidates = collect($rows)
            ->reject(fn (array $row) => ! empty($row['canceled']))
            ->map(fn (array $row) => $this->candidate($row, $shipment))
            ->filter(fn (array $candidate) => $candidate['id'] !== null)
            ->sortByDesc(fn (array $candidate) => ($candidate['matches_reference'] ? 2 : 0) + ($candidate['matches_service'] ? 1 : 0))
            ->values()
            ->all();

        $shipment->verification = ['searched_at' => now()->toIso8601String(), 'error' => null, 'candidates' => $candidates];
        $shipment->addEvent('Búsqueda en Envia: '.count($candidates).' envío(s) en esas fechas.', $staff);
        $shipment->save();

        return $shipment;
    }

    /**
     * El personal reconoce uno de los envíos encontrados como esta guía.
     */
    public function confirmCreated(EnviaShipment $shipment, string $candidateId, Staff $staff): EnviaShipment
    {
        $candidate = collect($this->freshVerification($shipment)['candidates'])->firstWhere('id', $candidateId);

        if (! $candidate || blank($candidate['tracking_number'])) {
            throw new InvalidArgumentException('Ese envío no está en la búsqueda o no tiene número de guía. Vuelve a buscar.');
        }

        if (EnviaShipment::query()->where('tracking_number', $candidate['tracking_number'])->whereKeyNot($shipment->id)->exists()) {
            throw new InvalidArgumentException('Esa guía ya está asociada a otro pedido.');
        }

        $shipment->fill([
            'status' => EnviaShipment::GENERATED,
            'active_order_id' => $shipment->order_id,
            'tracking_number' => $candidate['tracking_number'],
            'folio' => $candidate['folio'],
            'envia_shipment_id' => is_numeric($candidate['id']) ? (int) $candidate['id'] : null,
            'total_price' => $candidate['total'],
            'error_message' => null,
            'completed_at' => now(),
        ]);
        $shipment->addEvent("Verificado: la guía sí se creó en Envia ({$candidate['tracking_number']}). La etiqueta se descarga desde el panel de Envia.", $staff);
        $shipment->save();

        $this->note($shipment->order, $staff, "Envia: verificado, la guía {$candidate['tracking_number']} sí se creó.");

        app(ShipmentInstructionsNotifier::class)->send($shipment);

        return $shipment;
    }

    /**
     * El personal confirma, con una búsqueda reciente, que la guía no se
     * creó. Libera el pedido para un nuevo intento.
     */
    public function confirmNotCreated(EnviaShipment $shipment, Staff $staff): EnviaShipment
    {
        $this->freshVerification($shipment);

        $shipment->fill([
            'status' => EnviaShipment::FAILED,
            'active_order_id' => null,
            'error_message' => 'Verificado: la guía no se creó en Envia.',
            'completed_at' => $shipment->completed_at ?? now(),
        ]);
        $shipment->addEvent('Verificado: la guía no está en Envia. Se puede intentar de nuevo.', $staff);
        $shipment->save();

        $this->note($shipment->order, $staff, 'Envia: verificado, el intento de guía no se creó. Se puede volver a generar.');

        return $shipment;
    }

    private function freshVerification(EnviaShipment $shipment): array
    {
        if (! $shipment->needsVerification()) {
            throw new InvalidArgumentException('Este intento no necesita verificación.');
        }

        $verification = $shipment->verification ?? [];
        $searchedAt = isset($verification['searched_at']) ? now()->parse($verification['searched_at']) : null;

        if (! $searchedAt || $searchedAt->lt(now()->subMinutes(self::VERIFICATION_VALID_MINUTES)) || filled($verification['error'] ?? null)) {
            throw new InvalidArgumentException('Primero busca en Envia (la búsqueda debe ser exitosa y de los últimos '.self::VERIFICATION_VALID_MINUTES.' minutos).');
        }

        return $verification + ['candidates' => []];
    }

    /**
     * Resumen de un envío de GET /shipments para mostrarlo al personal.
     */
    private function candidate(array $row, EnviaShipment $shipment): array
    {
        $tracking = $row['tracking_number'] ?? ($row['packages'][0]['tracking_number'] ?? null);
        $references = array_filter([
            $row['order_identifier'] ?? null,
            $row['draft_order_reference'] ?? null,
            $row['order_id'] ?? null,
        ], 'is_scalar');

        // Datos del destinatario que traiga la respuesta (consignee_*), solo texto.
        $consignee = collect($row)
            ->filter(fn ($value, $key) => is_string($key) && str_starts_with($key, 'consignee_') && is_scalar($value) && $value !== '')
            ->map(fn ($value) => (string) $value)
            ->take(6)
            ->all();

        $service = is_scalar($row['service'] ?? null) ? (string) $row['service'] : null;

        return [
            'id' => is_scalar($row['id'] ?? null) ? (string) $row['id'] : null,
            'tracking_number' => is_scalar($tracking) ? (string) $tracking : null,
            'folio' => is_scalar($row['folio'] ?? null) ? (string) $row['folio'] : null,
            'service' => $service,
            'status' => is_scalar($row['status'] ?? null) ? (string) $row['status'] : null,
            'created_at' => is_scalar($row['created_at'] ?? null) ? (string) $row['created_at'] : null,
            'total' => is_numeric($row['grand_total'] ?? null) ? (float) $row['grand_total'] : (is_numeric($row['total'] ?? null) ? (float) $row['total'] : null),
            'consignee' => $consignee,
            'matches_reference' => in_array((string) $shipment->order_reference, array_map('strval', $references), true),
            'matches_service' => $service !== null && mb_strtolower($service) === mb_strtolower($shipment->service),
        ];
    }

    // ── Etiqueta ───────────────────────────────────────────────────────

    /**
     * PDF de la etiqueta: la copia guardada o, si no hay, se descarga de
     * Envia y se guarda. null si no está disponible.
     */
    public function labelPdf(EnviaShipment $shipment): ?string
    {
        if (! $shipment->isGenerated()) {
            return null;
        }

        $disk = Storage::disk('local');

        if ($shipment->label_path && $disk->exists($shipment->label_path)) {
            return $disk->get($shipment->label_path);
        }

        if (! $shipment->label_url || ! ($pdf = $this->pdfFrom($shipment->label_url, $shipment))) {
            return null;
        }

        $this->storeLabel($shipment, $pdf);

        return $pdf;
    }

    private function storeLabel(EnviaShipment $shipment, string $pdf): void
    {
        $path = "envia/labels/{$shipment->id}.pdf";
        Storage::disk('local')->put($path, $pdf);

        $shipment->label_path = $path;
        $shipment->addEvent('Etiqueta PDF guardada.');
        $shipment->save();
    }

    /**
     * La documentación no aclara si "label" es URL o el archivo en base64:
     * se aceptan ambos, siempre que el resultado sea un PDF.
     */
    private function pdfFrom(string $label, EnviaShipment $shipment): ?string
    {
        try {
            if (str_starts_with($label, 'https://')) {
                // Sin el token: la etiqueta vive en otro servidor.
                $response = Http::timeout(30)->connectTimeout(5)->get($label);
                $pdf = $response->successful() ? $response->body() : null;
            } else {
                $pdf = base64_decode($label, true) ?: null;
            }
        } catch (Throwable) {
            $pdf = null;
        }

        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
            // Sin la URL: puede llevar una firma de acceso.
            Log::warning('envia.label_unavailable', ['shipment_id' => $shipment->id]);

            return null;
        }

        return $pdf;
    }

    // ── Datos ──────────────────────────────────────────────────────────

    private function origin(EnviaSetting $settings, EnviaQuote $quote): array
    {
        $postcode = preg_replace('/\D/', '', (string) ($settings->sender_postcode ?: ShippingSetting::current()->origin_postcode));

        if ($postcode !== ($quote->origin['postcode'] ?? null)) {
            throw new InvalidArgumentException('El C.P. del remitente cambió desde la cotización. Vuelve a cotizar.');
        }

        $this->validatePhone($settings->sender_phone, 'del remitente');

        return array_filter([
            'name' => $settings->sender_name,
            'company' => $settings->sender_company,
            'email' => $settings->sender_email,
            'phone' => $settings->sender_phone,
            'street' => $settings->sender_street,
            'number' => $settings->sender_number,
            'district' => $settings->sender_district,
            // Los oficiales del C.P. con los que se cotizó.
            'city' => ($quote->origin['city'] ?? null) ?: $settings->sender_city,
            'state' => strtoupper((string) (($quote->origin['state'] ?? null) ?: $settings->sender_state)),
            'country' => config('envia.country'),
            'postalCode' => $postcode,
            'reference' => $settings->sender_reference,
        ], fn ($value) => filled($value));
    }

    /**
     * Destinatario confirmado por el personal; ciudad, estado y C.P. son
     * los oficiales con los que se cotizó.
     */
    private function destination(array $recipient, EnviaQuote $quote): array
    {
        $validator = Validator::make($recipient, [
            'name' => ['required', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-()]+$/'],
            'street' => ['required', 'string', 'max:150'],
            'number' => ['required', 'string', 'max:30'],
            'district' => ['required', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:255'],
        ], [], [
            'name' => 'nombre', 'company' => 'empresa', 'email' => 'correo', 'phone' => 'teléfono',
            'street' => 'calle', 'number' => 'número', 'district' => 'colonia', 'reference' => 'referencias',
        ]);

        if ($validator->fails()) {
            throw new InvalidArgumentException('Destinatario: '.$validator->errors()->first());
        }

        $data = $validator->validated();

        return array_filter([
            'name' => trim($data['name']),
            'company' => $data['company'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => trim($data['phone']),
            'street' => trim($data['street']),
            'number' => trim($data['number']),
            'district' => trim($data['district']),
            'city' => $quote->destination['city'] ?? null,
            'state' => $quote->destination['state'] ?? null,
            'country' => config('envia.country'),
            'postalCode' => $quote->destination['postcode'] ?? null,
            'reference' => $data['reference'] ?? null,
        ], fn ($value) => filled($value));
    }

    private function validatePhone(?string $phone, string $whose): void
    {
        if (! preg_match('/^\+?[0-9\s\-()]+$/', (string) $phone)) {
            throw new InvalidArgumentException("El teléfono {$whose} solo puede tener números, espacios, guiones, paréntesis y +.");
        }
    }

    private function orderPostcode(Order $order): string
    {
        return (string) preg_replace('/\D/', '', (string) $order->shippingAddress?->postcode);
    }

    /**
     * Comentario en la línea de tiempo del pedido (historial de Lunar).
     */
    private function note(Order $order, Staff $staff, string $content): void
    {
        activity()
            ->useLog('lunarpanel')
            ->performedOn($order)
            ->causedBy($staff)
            ->event('comment')
            ->withProperties(['content' => $content])
            ->log('comment');
    }
}
