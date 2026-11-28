<?php

namespace App\Http\Controllers;

use App\Models\Order;

class GuestOrderController extends Controller
{
    public function show(string $order)
    {
        $order = Order::with('items')
            ->whereNull('user_id')
            ->findOrFail($order);

        return response()->json($order->only([
            'id',
            'order_number',
            'status',
            'payment_status',
            'total',
            'discount_code',
            'discount_amount',
            'shipping_info',
            'shipping_method',
            'notes',
            'tracking_number',
            'shipping_carrier',
            'shipped_at',
            'created_at',
            'items',
        ]));
    }
}
