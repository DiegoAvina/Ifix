<?php

namespace App\Http\Controllers;

use App\Services\Order\OrderViewService;
use App\Services\Shipping\Envia\CustomerShipmentView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Lunar\Models\Order;

class OrderController extends Controller
{
    public function __construct(
        protected OrderViewService $orderView,
        protected CustomerShipmentView $shipmentView,
    ) {}

    /**
     * Historial de pedidos del usuario autenticado.
     */
    public function index(): View
    {
        $orders = Order::query()
            ->where('user_id', Auth::id())
            ->whereNotNull('reference')
            ->orderByDesc('created_at')
            ->get();

        return view('checkout.orders', [
            'orders' => $orders->map(fn (Order $order) => $this->orderView->map($order)),
            // Bloque "Envío" por pedido (etapa 9): solo lo guardado por el rastreo.
            'shipments' => $this->shipmentView->forOrders($orders),
        ]);
    }

    /**
     * Confirmación de un pedido puntual.
     *
     * Nunca confiamos en el {order} de la URL por sí solo: se
     * verifica que pertenezca al usuario autenticado antes de
     * mostrar nada.
     */
    public function show(Order $order): View
    {
        $this->orderView->ensureOwnership($order, Auth::id());

        return view('checkout.confirmation', [
            'order' => $this->orderView->map($order),
            'shipment' => $this->shipmentView->forOrder($order),
        ]);
    }

    /**
     * Bloque "Envío" ya renderizado, para que la página lo refresque sin
     * recargar y la escena 3D avance al nuevo estado. Solo lo guardado
     * por el rastreo (CustomerShipmentView): nunca consulta a Envia.
     */
    public function shipment(Request $request, Order $order): JsonResponse
    {
        $this->orderView->ensureOwnership($order, Auth::id());

        $shipment = $this->shipmentView->forOrder($order);

        abort_unless($shipment, 404);

        return response()->json([
            'state' => $shipment['state'],
            'headline' => $shipment['headline'],
            'head' => view('checkout.partials.shipment-head', ['shipment' => $shipment])->render(),
            // "Mis pedidos" usa la barra compacta; el detalle, las tarjetas de pasos.
            'steps' => view($request->query('vista') === 'lista' ? 'checkout.partials.shipment-progress' : 'checkout.partials.shipment-steps', ['shipment' => $shipment])->render(),
        ])->header('Cache-Control', 'no-store, private');
    }
}
