<?php

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InactiveProductPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $status): Product
    {
        return Product::create([
            'name'   => "Figura {$status}",
            'price'  => 25.00,
            'stock'  => 10,
            'status' => $status,
        ]);
    }

    public static function unavailableStatuses(): array
    {
        return [['inactive'], ['draft']];
    }

    #[DataProvider('unavailableStatuses')]
    public function test_no_se_puede_anadir_al_carrito_un_producto_no_activo(string $status): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product($status);

        $this->postJson('/api/cart/add', ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('error', 'Producto no disponible');

        $this->assertSame(0, CartItem::count());
    }

    public function test_se_puede_anadir_al_carrito_un_producto_activo(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product('active');

        $this->postJson('/api/cart/add', ['product_id' => $product->id, 'quantity' => 2])->assertOk();

        $this->assertSame(1, CartItem::count());
    }

    public function test_sync_descarta_productos_no_activos_y_mantiene_los_activos(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $active = $this->product('active');
        $inactive = $this->product('inactive');

        $response = $this->postJson('/api/cart/sync', ['items' => [
            ['product_id' => $active->id, 'quantity' => 1],
            ['product_id' => $inactive->id, 'quantity' => 3],
        ]])->assertOk();

        $items = $response->json('cart.items');
        $this->assertCount(1, $items);
        $this->assertSame($active->id, $items[0]['product_id']);
        $this->assertEquals(25.00, $response->json('cart.total_amount'));
    }

    public function test_checkout_rechaza_productos_no_activos(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $product = $this->product('inactive');

        $this->postJson('/api/stripe/checkout', [
            'shipping_info' => [
                'fullName'     => 'Cliente',
                'email'        => 'cliente@example.com',
                'address'      => 'Calle Falsa 123',
                'city'         => 'Madrid',
                'province'     => 'Madrid',
                'postalCode'   => '28001',
                'country_code' => 'ES',
                'phone'        => '+34 600 000 000',
            ],
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'variant' => 'painted']],
            'terms_accepted' => true,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error', "Producto no disponible: {$product->name}");
    }

    public function test_product_permite_asignacion_masiva_de_status_featured_y_sku(): void
    {
        $product = Product::create([
            'name'     => 'Figura',
            'price'    => 10,
            'stock'    => 1,
            'status'   => 'draft',
            'featured' => true,
            'sku'      => 'SKU-001',
        ])->fresh();

        $this->assertSame('draft', $product->status);
        $this->assertEquals(1, $product->featured);
        $this->assertSame('SKU-001', $product->sku);
    }
}
