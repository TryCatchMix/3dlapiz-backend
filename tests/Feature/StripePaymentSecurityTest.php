<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class StripePaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['services.stripe.secret' => 'sk_test_fake']);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        parent::tearDown();
    }

    private function pendingOrderFor(User $user, string $sessionId, int $stock = 5, int $quantity = 2): array
    {
        $product = Product::create(['name' => 'Figura', 'price' => 20.00, 'stock' => $stock]);

        $order = Order::create([
            'user_id'           => $user->id,
            'status'            => 'pending',
            'payment_status'    => 'pending',
            'stripe_session_id' => $sessionId,
            'total'             => 20.00 * $quantity,
            'shipping_info'     => ['fullName' => 'Cliente Real', 'phone' => '+34600000000'],
        ]);

        OrderItem::create([
            'order_id'     => $order->id,
            'product_id'   => $product->id,
            'variant'      => 'painted',
            'quantity'     => $quantity,
            'price'        => 20.00,
            'product_name' => $product->name,
        ]);

        return [$order, $product];
    }

    private function fakeStripeSession(array $session): void
    {
        $body = json_encode(array_merge([
            'object'         => 'checkout.session',
            'payment_intent' => 'pi_test_123',
            'currency'       => 'eur',
            'livemode'       => false,
        ], $session));

        ApiRequestor::setHttpClient(new class($body) implements ClientInterface {
            public function __construct(private string $body) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                return [$this->body, 200, []];
            }
        });
    }

    private function postSignedWebhook(array $event, string $secret = self::WEBHOOK_SECRET)
    {
        $payload = json_encode($event);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

        return $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE'          => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload);
    }

    private function completedEvent(array $session): array
    {
        return [
            'id'     => 'evt_test',
            'object' => 'event',
            'type'   => 'checkout.session.completed',
            'data'   => ['object' => array_merge([
                'object'         => 'checkout.session',
                'payment_intent' => 'pi_test_123',
                'currency'       => 'eur',
                'livemode'       => false,
            ], $session)],
        ];
    }

    public function test_confirm_payment_rechaza_pedido_de_otro_usuario(): void
    {
        $owner = User::factory()->create();
        $attacker = User::factory()->create();
        [$order, $product] = $this->pendingOrderFor($owner, 'cs_test_owner');
        $this->fakeStripeSession(['id' => 'cs_test_owner', 'payment_status' => 'paid']);

        Sanctum::actingAs($attacker);

        $response = $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_owner']);

        $response->assertStatus(403)->assertJsonMissing(['fullName' => 'Cliente Real']);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_confirm_payment_del_propietario_marca_pagado_y_descuenta_stock(): void
    {
        $owner = User::factory()->create();
        [$order, $product] = $this->pendingOrderFor($owner, 'cs_test_ok');
        $this->fakeStripeSession(['id' => 'cs_test_ok', 'payment_status' => 'paid']);

        Sanctum::actingAs($owner);

        $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_ok'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertTrue($order->fresh()->stock_deducted);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_confirm_payment_no_marca_pagado_si_la_sesion_no_esta_pagada(): void
    {
        $owner = User::factory()->create();
        [$order, $product] = $this->pendingOrderFor($owner, 'cs_test_unpaid');
        $this->fakeStripeSession(['id' => 'cs_test_unpaid', 'payment_status' => 'unpaid']);

        Sanctum::actingAs($owner);

        $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_unpaid'])->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_confirm_payment_rechaza_moneda_distinta_de_eur(): void
    {
        $owner = User::factory()->create();
        [$order] = $this->pendingOrderFor($owner, 'cs_test_usd');
        $this->fakeStripeSession(['id' => 'cs_test_usd', 'payment_status' => 'paid', 'currency' => 'usd']);

        Sanctum::actingAs($owner);

        $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_usd'])->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_confirm_payment_en_produccion_rechaza_sesiones_de_test(): void
    {
        $owner = User::factory()->create();
        [$order] = $this->pendingOrderFor($owner, 'cs_test_testmode');
        $this->fakeStripeSession(['id' => 'cs_test_testmode', 'payment_status' => 'paid', 'livemode' => false]);
        $this->app->detectEnvironment(fn () => 'production');

        Sanctum::actingAs($owner);

        $this->postJson('/api/stripe/confirm-payment', ['session_id' => 'cs_test_testmode'])->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_webhook_sin_secreto_configurado_es_rechazado(): void
    {
        config(['services.stripe.webhook_secret' => null]);
        $owner = User::factory()->create();
        [$order] = $this->pendingOrderFor($owner, 'cs_test_nosecret');

        $this->postSignedWebhook($this->completedEvent(['id' => 'cs_test_nosecret', 'payment_status' => 'paid']), '')
            ->assertStatus(500);

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_webhook_con_firma_invalida_es_rechazado(): void
    {
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
        $owner = User::factory()->create();
        [$order] = $this->pendingOrderFor($owner, 'cs_test_badsig');

        $this->postSignedWebhook($this->completedEvent(['id' => 'cs_test_badsig', 'payment_status' => 'paid']), 'whsec_otro')
            ->assertStatus(400);

        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_webhook_valido_y_pagado_marca_el_pedido(): void
    {
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
        $owner = User::factory()->create();
        [$order, $product] = $this->pendingOrderFor($owner, 'cs_test_webhook_ok');

        $this->postSignedWebhook($this->completedEvent(['id' => 'cs_test_webhook_ok', 'payment_status' => 'paid']))
            ->assertOk();

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_webhook_completado_sin_pago_no_marca_el_pedido(): void
    {
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
        $owner = User::factory()->create();
        [$order, $product] = $this->pendingOrderFor($owner, 'cs_test_webhook_unpaid');

        $this->postSignedWebhook($this->completedEvent(['id' => 'cs_test_webhook_unpaid', 'payment_status' => 'unpaid']))
            ->assertOk();

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_webhook_repetido_no_descuenta_stock_dos_veces(): void
    {
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
        $owner = User::factory()->create();
        [, $product] = $this->pendingOrderFor($owner, 'cs_test_webhook_twice');
        $event = $this->completedEvent(['id' => 'cs_test_webhook_twice', 'payment_status' => 'paid']);

        $this->postSignedWebhook($event)->assertOk();
        $this->postSignedWebhook($event)->assertOk();

        $this->assertSame(3, $product->fresh()->stock);
    }
}
