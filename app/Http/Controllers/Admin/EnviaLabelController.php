<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Shipping\EnviaShipment;
use App\Services\Shipping\Envia\EnviaLabelService;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Etiqueta PDF de una guía de Envia. Solo personal del panel con permiso
 * de pedidos. ?descargar=1 la baja como archivo; sin él se abre en el
 * navegador para imprimirla.
 */
class EnviaLabelController extends Controller
{
    public function __invoke(Request $request, EnviaShipment $shipment, EnviaLabelService $labels): Response
    {
        $staff = Auth::guard('staff')->user();

        if (! $staff) {
            return redirect()->guest(Filament::getPanel('lunar')->getLoginUrl());
        }

        abort_unless($staff->admin || $staff->checkPermissionTo('sales:manage-orders', 'staff'), 403);

        $pdf = $labels->labelPdf($shipment);

        abort_if($pdf === null, 404, 'La etiqueta no está disponible. Descárgala desde el panel de Envia.');

        $name = 'guia-'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $shipment->tracking_number).'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('descargar') ? 'attachment' : 'inline').'; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
