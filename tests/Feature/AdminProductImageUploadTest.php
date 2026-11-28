<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminProductImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private const UUID_PNG = '/^images\/3d_figures\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.png$/';

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }

    protected function tearDown(): void
    {
        foreach (ProductImage::pluck('image_url') as $url) {
            @unlink(public_path($url));
        }
        parent::tearDown();
    }

    private function pngNamed(string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, base64_decode(self::PNG_1X1));

        return new UploadedFile($path, $name, null, null, true);
    }

    public function test_store_ignora_el_nombre_y_extension_del_cliente(): void
    {
        $response = $this->post('/api/admin/products', [
            'name'   => 'Figura',
            'price'  => 10,
            'stock'  => 1,
            'images' => [$this->pngNamed('../../mi foto.jpg')],
        ], ['Accept' => 'application/json']);

        $response->assertCreated();

        $url = ProductImage::sole()->image_url;
        $this->assertMatchesRegularExpression(self::UUID_PNG, $url);
        $this->assertStringNotContainsString('foto', $url);
        $this->assertFileExists(public_path($url));
    }

    public function test_manage_images_genera_nombres_unicos_aunque_el_cliente_repita_nombre(): void
    {
        $product = Product::create(['name' => 'Figura', 'price' => 10, 'stock' => 1]);

        $this->post("/api/admin/products/{$product->id}/images", [
            'images' => [$this->pngNamed('../../foto.png'), $this->pngNamed('../../foto.png')],
        ], ['Accept' => 'application/json'])->assertOk();

        $urls = ProductImage::where('product_id', $product->id)->pluck('image_url');
        $this->assertCount(2, $urls);
        $this->assertCount(2, $urls->unique());
        foreach ($urls as $url) {
            $this->assertMatchesRegularExpression(self::UUID_PNG, $url);
            $this->assertFileExists(public_path($url));
        }
    }

    public function test_update_ignora_campos_que_no_son_del_modelo(): void
    {
        $product = Product::create(['name' => 'Figura', 'price' => 10, 'stock' => 1]);

        $this->putJson("/api/admin/products/{$product->id}", [
            'name'   => 'Figura editada',
            'status' => 'inactive',
            'weight' => 5,
        ])->assertOk();

        $this->assertSame('Figura editada', $product->fresh()->name);
        $this->assertSame('inactive', $product->fresh()->status);
    }
}
