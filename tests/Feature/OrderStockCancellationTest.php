<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderStockCancellationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function paidOrderFor(User $user, string $status, int $stock, int $quantity): array
    {
        $product = Product::create([
            'name'  => 'Figura Test',
            'price' => 20.00,
            'stock' => $stock,
        ]);

        $order = Order::create([
            'user_id'        => $user->id,
            'status'         => $status,
            'payment_status' => 'paid',
            'stock_deducted' => true,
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

    public function test_cliente_al_cancelar_repone_el_stock(): void
    {
        $user = User::factory()->create();
        [$order, $product] = $this->paidOrderFor($user, 'processing', stock: 3, quantity: 2);

        Sanctum::actingAs($user);

        $response = $this->postJson("/api/orders/{$order->id}/cancel");

        $response->assertStatus(200);
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertFalse($order->fresh()->stock_deducted);
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_admin_al_cancelar_repone_el_stock(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create();
        [$order, $product] = $this->paidOrderFor($customer, 'paid', stock: 3, quantity: 2);

        Sanctum::actingAs($admin);

        $response = $this->patchJson("/api/admin/orders/{$order->id}/status", [
            'status' => 'cancelled',
        ]);

        $response->assertStatus(200);
        $this->assertSame(5, $product->fresh()->stock);
        $this->assertFalse($order->fresh()->stock_deducted);
    }

    public function test_admin_cancelar_dos_veces_no_repone_de_mas(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create();
        [$order, $product] = $this->paidOrderFor($customer, 'paid', stock: 3, quantity: 2);

        Sanctum::actingAs($admin);

        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(200);
        $this->patchJson("/api/admin/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertStatus(200);

        $this->assertSame(5, $product->fresh()->stock);
    }
}
