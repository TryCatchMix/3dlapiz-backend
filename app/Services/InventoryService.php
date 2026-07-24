<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InventoryService
{
    /**
     * Descuenta el stock de los productos de una orden.
     *
     * Es idempotente: la bandera stock_deducted, combinada con el bloqueo de
     * fila (lockForUpdate), garantiza que el descuento ocurra una sola vez
     * aunque el webhook de Stripe y confirmPayment se ejecuten a la vez.
     *
     * @return bool  true si el stock se descontó en esta llamada.
     */
    public function deductForOrder(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->first();

            if (!$locked || $locked->stock_deducted) {
                return false;
            }

            $locked->load('items');

            foreach ($locked->items as $item) {
                $affected = Product::where('id', $item->product_id)
                    ->where('stock', '>=', $item->quantity)
                    ->decrement('stock', $item->quantity);

                if ($affected === 0) {
                    Log::warning('Sobreventa: stock insuficiente al descontar', [
                        'order_id'   => $locked->id,
                        'product_id' => $item->product_id,
                        'quantity'   => $item->quantity,
                    ]);

                    Product::where('id', $item->product_id)
                        ->decrement('stock', $item->quantity);
                }
            }

            $locked->update(['stock_deducted' => true]);

            return true;
        });
    }

    /**
     * Repone el stock de una orden previamente descontada (cancelación/reembolso).
     *
     * Es idempotente: solo repone si stock_deducted es true, y baja la bandera
     * para impedir reposiciones dobles.
     *
     * @return bool  true si el stock se repuso en esta llamada.
     */
    public function restockForOrder(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->first();

            if (!$locked || !$locked->stock_deducted) {
                return false;
            }

            $locked->load('items');

            foreach ($locked->items as $item) {
                Product::where('id', $item->product_id)
                    ->increment('stock', $item->quantity);
            }

            $locked->update(['stock_deducted' => false]);

            return true;
        });
    }
}
