<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Notifications\OrderShipped;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AdminOrderController extends Controller
{
    public function __construct(
        private \App\Services\InventoryService $inventory
    ) {
    }

   public function index(Request $request)
{
    $validated = $request->validate([
        'page'     => ['nullable', 'integer', 'min:1'],
        'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        'status'   => ['nullable', 'string', 'in:pending,processing,paid,shipped,delivered,cancelled,failed'],
        'search'   => ['nullable', 'string', 'max:100'],
    ]);

    // Límite duro: nunca confiar en el cliente
    $perPage = (int) ($validated['per_page'] ?? 25);

    $query = Order::query()
        ->withCount('items')          // ← no cargamos los items del pedido en el listado
        ->with(['user:id,email'])     // ← solo las columnas necesarias
        ->orderByDesc('created_at')
        ->orderByDesc('id');          // desempate estable → sin pedidos duplicados/saltados entre páginas

    if (!empty($validated['status'])) {
        $query->where('status', $validated['status']);
    }

    if (!empty($validated['search'])) {
        $raw  = $validated['search'];
        // Escapar comodines LIKE (% y _) para evitar escaneos de tabla completos
        $term = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $raw);

        $query->where(function ($q) use ($term, $raw) {
            $q->where('order_number', 'like', "%{$term}%");
            if (\Illuminate\Support\Str::isUuid($raw)) {
                $q->orWhere('id', $raw);
            }
        });
    }

    return response()->json($query->paginate($perPage)->withQueryString());
}

    public function show(string $id)
    {
        $order = Order::with(['items', 'user'])->findOrFail($id);
        return response()->json($order);
    }

    public function setTracking(Request $request, string $id)
    {
        $validated = $request->validate([
            'tracking_number'  => 'required|string|max:100',
            'shipping_carrier' => 'required|string|max:50',
        ]);

        $order = Order::with('user')->findOrFail($id);

        $order->update([
            'tracking_number'  => $validated['tracking_number'],
            'shipping_carrier' => $validated['shipping_carrier'],
            'status'           => 'shipped',
            'shipped_at'       => now(),
        ]);

        try {
            if ($order->user) {
                $order->user->notify(new OrderShipped($order));
            }
        } catch (\Throwable $e) {
            Log::error('Error enviando notificación de envío: ' . $e->getMessage(), ['order_id' => $order->id]);
        }

        return response()->json($order->fresh(['items', 'user']));
    }

    public function updateStatus(Request $request, string $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,paid,shipped,delivered,cancelled',
        ]);

        $order = Order::findOrFail($id);
        $previousStatus = $order->status;

        $order->update(['status' => $validated['status']]);

        if ($validated['status'] === 'cancelled' && $previousStatus !== 'cancelled') {
            $this->inventory->restockForOrder($order);
        }

        return response()->json($order->fresh());
    }
}
