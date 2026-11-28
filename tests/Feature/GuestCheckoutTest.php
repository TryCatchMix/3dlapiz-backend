<?php

namespace Tests\Feature;

use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderPaidAdmin;
use App\Notifications\OrderPaidCustomer;
use App\Notifications\OrderShipped;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesStripe;
use Tests\TestCase;

class GuestCheckoutTest extends TestCase
{
    use RefreshDatabase, FakesStripe;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['services.stripe.secret' => 'sk_test_fake', 'app.frontend_url' => 'https://tienda.test']);
        $this->product = Product::create(['name' => 'Figura', 'price' => 20.00, 'stock' => 5]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakesStripe();
        parent::tearDown();
    }

    private function checkoutPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'shipping_info' => [
                'fullName'     => 'Invitada Pérez',
                'email'        => '  Invitada@Example.COM ',
                'address'      => 'Calle Mayor 1',
                'address2'     => '3º B',
                'city'         => 'Sevilla',
                'province'     => 'Sevilla',
                'postalCode'   => '41001',
                'country_code' => 'ES',
                'phone'        => '+34 600 111 222',
            ],
            'items'          => [['product_id' => $this->product->id, 'quantity' => 2, 'variant' => 'painted']],
            'notes'          => 'Dejar en conserjería',
            'terms_accepted' => true,
        ], $overrides);
    }

    private function guestCheckout(array $overrides = [], string $sessionId = 'cs_test_guest')
    {
        $this->fakeStripeResponse(['id' => $sessionId, 'object' => 'checkout.session']);

        return $this->postJson('/api/stripe/checkout', $this->checkoutPayload($overrides));
    }

    private function paidGuestOrder(): Order
    {
        $order = Order::create([
            'guest_email'    => 'invitada@example.com',
            'status'         => 'paid',
            'payment_status' => 'paid',
            'total'          => 40,
            'shipping_info'  => ['fullName' => 'Invitada Pérez', 'email' => 'invitada@example.com'],
        ]);
        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $this->product->id,
            'variant'      => 'painted',
            'quantity'     => 2,
            'price'        => 20,
            'product_name' => 'Figura',
        ]);

        return $order;
    }

    private function trackingApiUrl(Order $order): string
    {
        $query = parse_url($order->guestTrackingPath(), PHP_URL_QUERY);

        return "/api/guest-orders/{$order->id}?{$query}";
    }

    public function test_invitado_puede_crear_pedido_con_todos_sus_datos(): void
    {
        $response = $this->guestCheckout()->assertOk()->assertJsonPath('session_id', 'cs_test_guest');

        $token = $response->json('guest_token');
        $this->assertIsString($token);
        $this->assertSame(64, strlen($token));

        $order = Order::sole();
        $this->assertNull($order->user_id);
        $this->assertSame('invitada@example.com', $order->guest_email);
        $this->assertSame('Dejar en conserjería', $order->notes);
        $this->assertNotNull($order->terms_accepted_at);
        $this->assertSame('3º B', $order->shipping_info['address2']);
        $this->assertSame('Sevilla', $order->shipping_info['province']);
        $this->assertSame('+34600111222', $order->shipping_info['phone']);
        $this->assertSame(hash('sha256', $token), $order->guest_token_hash);
        $this->assertArrayNotHasKey('guest_token_hash', $order->toArray());

        $params = end($this->stripeRequests)['params'];
        $this->assertSame('invitada@example.com', $params['customer_email']);
        $this->assertSame('3º B', $params['payment_intent_data']['shipping']['address']['line2']);
        $this->assertSame('Sevilla', $params['payment_intent_data']['shipping']['address']['state']);
    }

    public static function requiredFields(): array
    {
        return [
            'términos'  => ['terms_accepted', ['terms_accepted' => false]],
            'provincia' => ['shipping_info.province', ['shipping_info' => ['province' => '']]],
            'email'     => ['shipping_info.email', ['shipping_info' => ['email' => 'no-es-un-email']]],
            'teléfono'  => ['shipping_info.phone', ['shipping_info' => ['phone' => 'abc']]],
            'dirección' => ['shipping_info.address', ['shipping_info' => ['address' => '']]],
        ];
    }

    #[DataProvider('requiredFields')]
    public function test_checkout_exige_los_datos_obligatorios(string $field, array $overrides): void
    {
        $this->guestCheckout($overrides)->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertSame(0, Order::count());
    }

    public function test_checkout_rechaza_notas_demasiado_largas(): void
    {
        $this->guestCheckout(['notes' => str_repeat('a', 501)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('notes');
    }

    public function test_usuario_autenticado_sigue_asociando_el_pedido_a_su_cuenta(): void
    {
        $user = User::factory()->create(['email' => 'cliente@example.com']);
        Sanctum::actingAs($user);

        $response = $this->guestCheckout()->assertOk();

        $this->assertNull($response->json('guest_token'));
        $order = Order::sole();
        $this->assertSame($user->id, $order->user_id);
        $this->assertNull($order->guest_email);
        $this->assertNull($order->guest_token_hash);
        $this->assertSame('cliente@example.com', end($this->stripeRequests)['params']['customer_email']);
    }

    public function test_invitado_con_email_de_cuenta_existente_no_se_vincula_a_ella(): void
    {
        $registered = User::factory()->create(['email' => 'invitada@example.com']);

        $this->guestCheckout()->assertOk();

        $order = Order::sole();
        $this->assertNull($order->user_id);
        $this->assertSame(0, Order::where('user_id', $registered->id)->count());
    }

    public function test_invitado_confirma_el_pago_con_su_token(): void
    {
        $token = $this->guestCheckout()->json('guest_token');
        $this->fakeStripeSession(['id' => 'cs_test_guest', 'payment_status' => 'paid']);

        $response = $this->postJson('/api/stripe/confirm-payment', [
            'session_id'  => 'cs_test_guest',
            'guest_token' => $token,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertStringStartsWith('/order-tracking/', $response->json('tracking_url'));
        $this->assertArrayNotHasKey('guest_token_hash', $response->json('order'));
        $this->assertSame('paid', Order::sole()->payment_status);
        $this->assertSame(3, $this->product->fresh()->stock);

        Notification::assertSentOnDemand(
            OrderPaidCustomer::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'invitada@example.com'
        );
    }

    public function test_confirmar_pedido_de_invitado_sin_token_valido_es_rechazado(): void
    {
        $this->guestCheckout()->assertOk();
        $this->fakeStripeSession(['id' => 'cs_test_guest', 'payment_status' => 'paid']);

        $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_guest'])->assertStatus(403);
        $this->postJson('/api/stripe/confirm-payment', [
            'session_id'  => 'cs_test_guest',
            'guest_token' => str_repeat('x', 64),
        ])->assertStatus(403);

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_guest'])->assertStatus(403);

        $this->assertSame('pending', Order::sole()->payment_status);
        $this->assertSame([], array_filter($this->stripeRequests, fn ($r) => $r['method'] === 'get'));
    }

    public function test_pedido_de_usuario_no_se_confirma_sin_sesion_aunque_se_envie_token(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->guestCheckout()->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/stripe/confirm-payment', [
            'session_id'  => 'cs_test_guest',
            'guest_token' => str_repeat('x', 64),
        ])->assertStatus(403);
    }

    public function test_enlace_firmado_muestra_el_pedido_del_invitado(): void
    {
        $order = $this->paidGuestOrder();

        $response = $this->getJson($this->trackingApiUrl($order))
            ->assertOk()
            ->assertJsonPath('order_number', $order->order_number)
            ->assertJsonCount(1, 'items');

        $this->assertArrayNotHasKey('guest_token_hash', $response->json());
        $this->assertArrayNotHasKey('guest_email', $response->json());
        $this->assertArrayNotHasKey('user_id', $response->json());
    }

    public function test_enlace_sin_firma_manipulado_o_caducado_es_rechazado(): void
    {
        $order = $this->paidGuestOrder();
        $url = $this->trackingApiUrl($order);

        $this->getJson("/api/guest-orders/{$order->id}")->assertStatus(403);
        $this->getJson(substr($url, 0, -1) . (str_ends_with($url, 'a') ? 'b' : 'a'))->assertStatus(403);

        $other = $this->paidGuestOrder();
        $this->getJson(str_replace($order->id, $other->id, $url))->assertStatus(403);

        $this->travel(Order::GUEST_LINK_TTL_DAYS + 1)->days();
        $this->getJson($url)->assertStatus(403);
    }

    public function test_enlace_firmado_no_expone_pedidos_de_usuarios_registrados(): void
    {
        $order = $this->paidGuestOrder();
        $order->forceFill(['user_id' => User::factory()->create()->id])->save();

        $this->getJson($this->trackingApiUrl($order))->assertNotFound();
    }

    public function test_email_de_confirmacion_del_invitado_lleva_enlace_de_seguimiento(): void
    {
        $order = $this->paidGuestOrder();

        $mail = (new OrderPaidCustomer($order))->toMail(new AnonymousNotifiable());

        $this->assertStringStartsWith("https://tienda.test/order-tracking/{$order->id}?", $mail->viewData['orderUrl']);
        $this->assertStringContainsString('signature=', $mail->viewData['orderUrl']);
        $this->assertSame('Invitada Pérez', $mail->viewData['customerName']);
    }

    public function test_admin_al_enviar_pedido_de_invitado_le_notifica_por_email(): void
    {
        $order = $this->paidGuestOrder();
        Sanctum::actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));

        $this->patchJson("/api/admin/orders/{$order->id}/tracking", [
            'tracking_number'  => 'TRK123',
            'shipping_carrier' => 'Correos',
        ])->assertOk();

        Notification::assertSentOnDemand(
            OrderShipped::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'invitada@example.com'
        );
    }

    private function discount(array $attributes = []): DiscountCode
    {
        return DiscountCode::create(array_merge([
            'code'              => 'INVITADO10',
            'percentage'        => 10,
            'max_uses_per_user' => 1,
            'active'            => true,
            'stripe_coupon_id'  => 'coupon_test',
        ], $attributes));
    }

    public function test_invitado_puede_validar_y_usar_un_codigo_de_descuento(): void
    {
        $discount = $this->discount();

        $this->postJson('/api/discounts/validate', ['code' => 'invitado10', 'subtotal' => 40])
            ->assertOk()
            ->assertJsonPath('discount_amount', 4);

        $this->guestCheckout(['discount_code' => 'INVITADO10'])->assertOk();

        $use = $discount->uses()->sole();
        $this->assertNull($use->user_id);
        $this->assertSame('invitada@example.com', $use->email);
        $this->assertSame(1, $discount->fresh()->used_count);
        $this->assertSame([['coupon' => 'coupon_test']], end($this->stripeRequests)['params']['discounts']);
    }

    public function test_limite_de_usos_del_codigo_se_aplica_por_email_al_invitado(): void
    {
        $this->discount();

        $this->guestCheckout(['discount_code' => 'INVITADO10'], 'cs_test_1')->assertOk();

        $this->guestCheckout([
            'discount_code' => 'INVITADO10',
            'shipping_info' => ['email' => 'INVITADA@example.com'],
        ], 'cs_test_2')
            ->assertStatus(422)
            ->assertJsonPath('error', 'Ya has usado este código el máximo de veces.');

        $this->assertSame(1, Order::count());
    }

    private function mixedVariantOrder(): Order
    {
        $unpaintable = Product::create(['name' => 'Manolo', 'price' => 300, 'unpainted_price' => 100, 'stock' => 3]);
        $order = $this->paidGuestOrder();
        $order->update(['notes' => 'Dejar en conserjería', 'shipping_info' => [
            'fullName' => 'Invitada Pérez', 'email' => 'invitada@example.com', 'phone' => '+34600111222',
            'address' => 'Calle Mayor 1', 'address2' => '3º B', 'postalCode' => '41001',
            'city' => 'Sevilla', 'province' => 'Sevilla', 'country_code' => 'ES',
        ]]);
        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $unpaintable->id,
            'variant'      => 'unpainted',
            'quantity'     => 1,
            'price'        => 100,
            'product_name' => 'Manolo',
        ]);

        return $order->fresh('items');
    }

    public function test_stripe_muestra_la_variante_de_cada_figura(): void
    {
        $unpaintable = Product::create(['name' => 'Manolo', 'price' => 300, 'unpainted_price' => 100, 'stock' => 3]);

        $this->guestCheckout(['items' => [
            ['product_id' => $unpaintable->id, 'quantity' => 1, 'variant' => 'unpainted'],
            ['product_id' => $this->product->id, 'quantity' => 1, 'variant' => 'painted'],
        ]])->assertOk();

        $lines = collect(end($this->stripeRequests)['params']['line_items'])
            ->map(fn ($l) => [$l['price_data']['product_data']['name'], $l['price_data']['unit_amount']])
            ->all();

        $this->assertSame([
            ['Manolo (Sin pintar)', 10000],
            ['Figura (Pintada a mano)', 2000],
            ['Envío', $lines[2][1]],
        ], $lines);
        $this->assertEqualsCanonicalizing(['unpainted', 'painted'], Order::sole()->items->pluck('variant')->all());
    }

    public function test_email_del_cliente_indica_la_variante_de_cada_figura(): void
    {
        $order = $this->mixedVariantOrder();

        $html = (string) (new OrderPaidCustomer($order))->toMail(new AnonymousNotifiable())->render();

        $this->assertMatchesRegularExpression('/Figura<\/strong>.*?Pintada a mano/s', $html);
        $this->assertMatchesRegularExpression('/Manolo<\/strong>.*?Sin pintar/s', $html);
        $this->assertStringContainsString('3º B', $html);
        $this->assertStringContainsString('41001 Sevilla, Sevilla', $html);
    }

    public function test_email_del_admin_incluye_variantes_y_todos_los_datos_de_envio(): void
    {
        $order = $this->mixedVariantOrder();

        $mail = (new OrderPaidAdmin($order))->toMail(new AnonymousNotifiable());
        $text = implode("\n", $mail->introLines);

        $this->assertStringContainsString('2× Figura (Pintada a mano)', $text);
        $this->assertStringContainsString('1× Manolo (Sin pintar)', $text);
        $this->assertStringContainsString('Calle Mayor 1, 3º B, 41001 Sevilla, Sevilla, ES', $text);
        $this->assertStringContainsString('Dejar en conserjería', $text);
        $this->assertStringContainsString('Invitado (sin cuenta)', $text);
    }
}
