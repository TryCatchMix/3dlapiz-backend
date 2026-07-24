<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private InventoryService $inventory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->inventory = app(InventoryService::class);
    }

    private function makeOrderWithItem(int $stock, int $quantity, bool $deducted = false): array
    {
        $user = User::factory()->create();

        $product = Product::create([
            'name'  => 'Figura Test',
            'price' => 20.00,
            'stock' => $stock,
        ]);

        $order = Order::create([
            'user_id'        => $user->id,
            'status'         => 'paid',
            'payment_status' => 'paid',
            'stock_deducted' => $deducted,
            'total'          => 20.00 * $quantity,
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $product->id,
            'quantity'     => $quantity,
            'price'        => 20.00,
            'product_name' => $product->name,
        ]);

        return [$order, $product];
    }

    public function test_deduct_descuenta_stock_y_marca_la_bandera(): void
    {
        [$order, $product] = $this->makeOrderWithItem(stock: 10, quantity: 3);

        $result = $this->inventory->deductForOrder($order);

        $this->assertTrue($result);
        $this->assertSame(7, $product->fresh()->stock);
        $this->assertTrue($order->fresh()->stock_deducted);
    }

    public function test_deduct_es_idempotente(): void
    {
        [$order, $product] = $this->makeOrderWithItem(stock: 10, quantity: 3);

        $this->inventory->deductForOrder($order);
        $second = $this->inventory->deductForOrder($order);

        $this->assertFalse($second);
        $this->assertSame(7, $product->fresh()->stock);
    }

    public function test_deduct_con_sobreventa_descuenta_igualmente(): void
    {
        [$order, $product] = $this->makeOrderWithItem(stock: 1, quantity: 3);

        $result = $this->inventory->deductForOrder($order);

        $this->assertTrue($result);
        $this->assertSame(-2, $product->fresh()->stock);
        $this->assertTrue($order->fresh()->stock_deducted);
    }

    public function test_restock_repone_stock_y_baja_la_bandera(): void
    {
        [$order, $product] = $this->makeOrderWithItem(stock: 7, quantity: 3, deducted: true);

        $result = $this->inventory->restockForOrder($order);

        $this->assertTrue($result);
        $this->assertSame(10, $product->fresh()->stock);
        $this->assertFalse($order->fresh()->stock_deducted);
    }

    public function test_restock_es_idempotente(): void
    {
        [$order, $product] = $this->makeOrderWithItem(stock: 7, quantity: 3, deducted: true);

        $this->inventory->restockForOrder($order);
        $second = $this->inventory->restockForOrder($order);

        $this->assertFalse($second);
        $this->assertSame(10, $product->fresh()->stock);
    }

    public function test_restock_no_hace_nada_si_nunca_se_desconto(): void
    {
        [$order, $product] = $this->makeOrderWithItem(stock: 10, quantity: 3, deducted: false);

        $result = $this->inventory->restockForOrder($order);

        $this->assertFalse($result);
        $this->assertSame(10, $product->fresh()->stock);
    }
}
