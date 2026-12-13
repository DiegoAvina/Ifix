<?php

namespace App\Mail\Orders;

use App\Models\Shipping\EnviaShipment;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Lunar\Admin\Filament\Resources\OrderResource;

/**
 * Instrucciones al personal cuando se genera la guía de un pedido: qué
 * empacar, la etiqueta (adjunta) y a dónde llevar el paquete: la sucursal
 * de origen en servicios "Sucursal a puerta", o esperar la recolección en
 * los puerta a puerta (se coordina fuera del sistema).
 */
class StaffShipmentInstructions extends Mailable
{
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public EnviaShipment $shipment) {}

    public function envelope(): Envelope
    {
        $reference = $this->shipment->order?->reference ?: '#'.$this->shipment->order_id;
        $branch = $this->shipment->origin_branch;

        return new Envelope(
            subject: ($this->shipment->sandbox ? '[PRUEBA] ' : '').($branch
                ? "Pedido {$reference}: llevar a sucursal {$this->carrierName()} {$branch['code']}"
                : "Pedido {$reference}: guía lista, espera la recolección"),
        );
    }

    public function content(): Content
    {
        $order = $this->shipment->order;

        return new Content(
            markdown: 'emails.orders.staff-shipment-instructions',
            with: [
                'shipment' => $this->shipment,
                'reference' => $order?->reference ?: '#'.$this->shipment->order_id,
                'carrier' => $this->carrierName(),
                'service' => $this->shipment->option['serviceDescription'] ?? $this->shipment->service,
                'branch' => $this->shipment->origin_branch,
                'lines' => $order ? $order->lines()->where('type', '!=', 'shipping')->get()->map(fn ($line) => [
                    'name' => $line->description,
                    'option' => $line->option,
                    'quantity' => (int) $line->quantity,
                    'sku' => $line->identifier,
                ])->all() : [],
                'box' => $this->shipment->box['name'] ?? 'Caja',
                'weight' => rtrim(rtrim(number_format((float) $this->shipment->weight_kg, 3, '.', ''), '0'), '.'),
                'hasLabel' => $this->labelPath() !== null,
                'orderUrl' => $order ? OrderResource::getUrl('order', ['record' => $order], panel: 'lunar') : null,
                'labelUrl' => route('admin.envia.label', $this->shipment),
            ],
        );
    }

    /**
     * La etiqueta en PDF (copia privada), si ya se guardó.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $path = $this->labelPath();

        return $path ? [
            Attachment::fromStorageDisk('local', $path)
                ->as('guia-'.($this->shipment->tracking_number ?: $this->shipment->id).'.pdf')
                ->withMime('application/pdf'),
        ] : [];
    }

    private function labelPath(): ?string
    {
        $path = $this->shipment->label_path;

        return filled($path) && Storage::disk('local')->exists($path) ? $path : null;
    }

    private function carrierName(): string
    {
        return (string) ($this->shipment->option['carrierDescription'] ?? ucfirst($this->shipment->carrier));
    }
}
