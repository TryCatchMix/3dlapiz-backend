<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderPaidAdmin;
use App\Notifications\OrderPaidCustomer;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;
use Stripe\Webhook;

class StripeController extends Controller
{
    public function __construct(
        private \App\Services\InventoryService $inventory
    ) {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    public function createCheckoutSession(
        Request $request,
        \App\Services\ShippingService $shipping,
        \App\Services\DiscountService $discountService
    ) {
        $validated = $request->validate([
            'shipping_info' => 'required|array',
            'shipping_info.fullName' => 'required|string|max:120',
            'shipping_info.email' => 'required|email',
            'shipping_info.address' => 'required|string|max:255',
            'shipping_info.address2' => 'nullable|string|max:120',
            'shipping_info.city' => 'required|string|max:100',
            'shipping_info.province' => 'required|string|max:100',
            'shipping_info.postalCode' => 'required|string|max:20',
            'shipping_info.country_code' => ['required', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'shipping_info.phone' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s\-().]{7,20}$/'],

            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.variant' => ['required', 'in:painted,unpainted'],

            'discount_code' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:500',
            'terms_accepted' => 'accepted',
        ]);

        // Normalizar teléfono (quita espacios, guiones, paréntesis, etc.)
        $validated['shipping_info']['phone'] = self::normalizePhone($validated['shipping_info']['phone']);
        $validated['shipping_info']['email'] = strtolower(trim($validated['shipping_info']['email']));

        $user = $request->user('sanctum');
        $guestEmail = $user ? null : $validated['shipping_info']['email'];

        // 1) Precio de envío recalculado en backend
        try {
            $shippingPrice = $shipping->priceFor($validated['shipping_info']['country_code']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        // 2) Resolver productos y calcular precios reales (nunca confiar en el frontend)
        $productIds = collect($validated['items'])->pluck('product_id')->unique()->values();
        $products = Product::with('images')->whereIn('id', $productIds)->get()->keyBy('id');

        $resolvedItems = [];
        $subtotal = 0;

        foreach ($validated['items'] as $item) {
            $product = $products->get($item['product_id']);
            if (!$product) {
                return response()->json(['error' => "Producto no encontrado: {$item['product_id']}"], 422);
            }
            if ($product->status !== 'active') {
                return response()->json(['error' => "Producto no disponible: {$product->name}"], 422);
            }
            if ($product->stock < $item['quantity']) {
                return response()->json(['error' => "Stock insuficiente para {$product->name}"], 422);
            }

            $variant = $item['variant'];
            try {
                $price = $product->priceForVariant($variant);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['error' => "{$product->name}: {$e->getMessage()}"], 422);
            }

            $resolvedItems[] = compact('product', 'variant', 'price') + ['quantity' => $item['quantity']];
            $subtotal += $price * $item['quantity'];
        }

        // 3) Validar código de descuento (si viene) y preparar cupón Stripe
        $discount = null;
        $discountAmount = 0;
        $stripeCouponId = null;

        if (!empty($validated['discount_code'])) {
            try {
                $discount = $discountService->validate(
                    $validated['discount_code'],
                    $user?->id,
                    $subtotal,
                    $guestEmail
                );
                $discountAmount = $discountService->amountFor($discount, $subtotal);
                $stripeCouponId = $discountService->getOrCreateStripeCoupon($discount);
            } catch (\InvalidArgumentException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        // 4) Total final
        $total = max(0, ($subtotal - $discountAmount) + $shippingPrice);

        if ($total < 0.5) {
            return response()->json(['error' => 'El total debe ser al menos 0,50€.'], 422);
        }

        // 5) Crear orden + sesión Stripe en transacción
        try {
            return DB::transaction(function () use (
                $user,
                $guestEmail,
                $validated,
                $resolvedItems,
                $shippingPrice,
                $total,
                $discount,
                $discountAmount,
                $stripeCouponId
            ) {
                $order = Order::create([
                    'user_id'         => $user?->id,
                    'guest_email'     => $guestEmail,
                    'status'          => 'pending',
                    'payment_status'  => 'pending',
                    'total'           => $total,
                    'shipping_info'   => $validated['shipping_info'],
                    'shipping_method' => [
                        'country_code' => strtoupper($validated['shipping_info']['country_code']),
                        'price'        => $shippingPrice,
                    ],
                    'discount_code'   => $discount?->code,
                    'discount_amount' => $discountAmount,
                    'notes'           => $validated['notes'] ?? null,
                    'terms_accepted_at' => now(),
                ]);

                // Registrar el uso del código en BD
                if ($discount) {
                    $discount->uses()->create([
                        'user_id'           => $user?->id,
                        'email'             => $user ? strtolower($user->email) : $guestEmail,
                        'order_id'          => $order->id,
                        'amount_discounted' => $discountAmount,
                        'used_at'           => now(),
                    ]);
                    $discount->increment('used_count');
                }

                // Line items para Stripe (precios SIN descuento — Stripe lo aplica con el cupón)
                $lineItems = [];

                foreach ($resolvedItems as $r) {
                    /** @var \App\Models\Product $product */
                    $product = $r['product'];

                    OrderItem::create([
                        'order_id'      => $order->id,
                        'product_id'    => $product->id,
                        'quantity'      => $r['quantity'],
                        'variant'       => $r['variant'],
                        'price'         => $r['price'],
                        'product_name'  => $product->name,
                        'product_image' => optional($product->images->first())->image_url,
                    ]);

                    $lineItems[] = [
                        'price_data' => [
                            'currency' => 'eur',
                            'product_data' => [
                                'name' => $product->name . ' (' . OrderItem::labelForVariant($r['variant']) . ')',
                            ],
                            'unit_amount' => (int) round($r['price'] * 100),
                        ],
                        'quantity' => $r['quantity'],
                    ];
                }

                if ($shippingPrice > 0) {
                    $lineItems[] = [
                        'price_data' => [
                            'currency' => 'eur',
                            'product_data' => ['name' => 'Envío'],
                            'unit_amount' => (int) round($shippingPrice * 100),
                        ],
                        'quantity' => 1,
                    ];
                }

                // Construir params de Stripe
                $sessionParams = [
                    'payment_method_types' => ['card'],
                    'line_items'           => $lineItems,
                    'mode'                 => 'payment',
                    'success_url'          => rtrim(config('app.frontend_url'), '/') . '/order-success?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url'           => rtrim(config('app.frontend_url'), '/') . '/cart',
                    'customer_email'       => $user?->email ?? $guestEmail,
                    'payment_intent_data'  => [
                        'shipping' => [
                            'name' => $validated['shipping_info']['fullName'],
                            'phone' => $validated['shipping_info']['phone'],
                            'address' => [
                                'line1'       => $validated['shipping_info']['address'],
                                'line2'       => $validated['shipping_info']['address2'] ?? null,
                                'city'        => $validated['shipping_info']['city'],
                                'state'       => $validated['shipping_info']['province'],
                                'postal_code' => $validated['shipping_info']['postalCode'],
                                'country'     => strtoupper($validated['shipping_info']['country_code']),
                            ],
                        ],
                    ],
                ];

                // Aplicar cupón Stripe si hay descuento
                if ($stripeCouponId) {
                    $sessionParams['discounts'] = [
                        ['coupon' => $stripeCouponId],
                    ];
                }

                $session = Session::create($sessionParams);

                $order->update(['stripe_session_id' => $session->id]);

                $response = ['session_id' => $session->id];

                if ($order->isGuest()) {
                    $response['guest_token'] = $order->issueGuestToken();
                }

                return response()->json($response);
            });
        } catch (ApiErrorException $e) {
            Log::error('Stripe error: ' . $e->getMessage());
            return response()->json(['error' => 'Error procesando el pago.'], 500);
        } catch (\Exception $e) {
            Log::error('Checkout error: ' . $e->getMessage());
            return response()->json(['error' => 'Error creando el pedido.'], 500);
        }
    }

    public function confirmPayment(Request $request)
    {
        $validated = $request->validate([
            'session_id'  => 'required|string|max:255',
            'guest_token' => 'nullable|string|max:128',
        ]);

        $order = Order::where('stripe_session_id', $validated['session_id'])->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Orden no encontrada',
            ], 404);
        }

        if (!$this->canAccessOrder($request, $order, $validated['guest_token'] ?? null)) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado',
            ], 403);
        }

        try {
            $session = Session::retrieve($validated['session_id']);

            if ($session->id === $order->stripe_session_id && $this->sessionIsSettled($session, $order)) {
                $this->markOrderAsPaid($order, $session->payment_intent);
            }
        } catch (ApiErrorException $e) {
            Log::error('Stripe confirmation error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al confirmar el pago',
            ], 500);
        }

        $order = $order->fresh()->load('items');
        $payload = ['success' => true, 'order' => $order];

        if ($order->isGuest()) {
            $payload['tracking_url'] = $order->guestTrackingPath();
        }

        return response()->json($payload);
    }

    private function canAccessOrder(Request $request, Order $order, ?string $guestToken): bool
    {
        if ($order->isGuest()) {
            return $order->matchesGuestToken($guestToken);
        }

        $user = $request->user('sanctum');

        return $user !== null && $order->user_id === $user->id;
    }

    public function handleWebhook(Request $request)
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $endpointSecret = config('services.stripe.webhook_secret');

        if (empty($endpointSecret)) {
            Log::critical('STRIPE_WEBHOOK_SECRET no configurado: webhook rechazado.');
            return response()->json(['error' => 'Webhook not configured'], 500);
        }

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $endpointSecret);
        } catch (\UnexpectedValueException $e) {
            Log::error('Invalid webhook payload');
            return response()->json(['error' => 'Invalid payload'], 400);
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            Log::error('Invalid webhook signature');
            return response()->json(['error' => 'Invalid signature'], 400);
        }

        switch ($event->type) {
            case 'checkout.session.completed':
                $this->handleCheckoutCompleted($event->data->object);
                break;

            case 'checkout.session.expired':
                $this->handleCheckoutExpired($event->data->object);
                break;

            default:
                Log::info('Unhandled Stripe event: ' . $event->type);
        }

        return response()->json(['status' => 'success']);
    }

    private function handleCheckoutCompleted($session): void
    {
        $order = Order::where('stripe_session_id', $session->id)->first();
        if (!$order) return;

        if (!$this->sessionIsSettled($session, $order)) {
            return;
        }

        $this->markOrderAsPaid($order, $session->payment_intent ?? null);
    }

    private function sessionIsSettled($session, Order $order): bool
    {
        $paid = ($session->payment_status ?? null) === 'paid';
        $currencyOk = strtolower((string) ($session->currency ?? 'eur')) === 'eur';
        $liveOk = app()->isProduction() ? ((bool) ($session->livemode ?? false)) : true;

        if (!$paid || !$currencyOk || !$liveOk) {
            Log::warning('Sesión de Stripe rechazada en la conciliación', [
                'order_id'       => $order->id,
                'payment_status' => $session->payment_status ?? null,
                'currency'       => $session->currency ?? null,
                'livemode'       => $session->livemode ?? null,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Marca una orden como pagada y descuenta el stock de forma idempotente.
     *
     * Este método puede ser invocado casi simultáneamente por el webhook de
     * Stripe y por confirmPayment (página de éxito del frontend). El bloqueo de
     * fila (lockForUpdate) dentro de la transacción garantiza que la transición
     * a "paid" —y por tanto el descuento de stock— ocurra una sola vez.
     */
    private function markOrderAsPaid(Order $order, ?string $paymentIntent = null): void
    {
        $justPaid = DB::transaction(function () use ($order, $paymentIntent) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->first();

            if (!$locked || $locked->payment_status === 'paid') {
                return false;
            }

            $locked->update([
                'status'         => 'paid',
                'payment_status' => 'paid',
                'payment_intent' => $paymentIntent ?? $locked->payment_intent,
            ]);

            return true;
        });

        if ($justPaid) {
            $this->inventory->deductForOrder($order);
            $this->notifyOrderPaid($order->fresh());
        }
    }

    private function handleCheckoutExpired($session): void
    {
        $order = Order::where('stripe_session_id', $session->id)->first();

        if ($order && $order->payment_status === 'pending') {
            $order->update([
                'payment_status' => 'failed',
            ]);

            Log::info('Order marked as failed due to session expiry', ['order_id' => $order->id]);
        }
    }

    private function notifyOrderPaid(Order $order): void
    {
        try {
            $order->loadMissing(['user', 'items']);

            $order->notifyCustomer(new OrderPaidCustomer($order));

            $adminEmail = config('mail.admin_notification_email')
                ?? env('ADMIN_NOTIFICATION_EMAIL');

            if ($adminEmail) {
                Notification::route('mail', $adminEmail)
                    ->notify(new OrderPaidAdmin($order));
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudieron enviar notificaciones del pedido: ' . $e->getMessage(), [
                'order_id' => $order->id,
            ]);
        }
    }

    public function success(Request $request)
    {
        $sessionId = $request->get('session_id');

        try {
            $session = Session::retrieve($sessionId);

            return response()->json([
                'status' => 'success',
                'session' => $session,
                'payment_status' => $session->payment_status,
            ]);
        } catch (ApiErrorException $e) {
            Log::error('Error retrieving session: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Error al recuperar la sesión',
            ], 500);
        }
    }

    public function cancel()
    {
        return response()->json([
            'status' => 'cancelled',
            'message' => 'Pago cancelado por el usuario',
        ]);
    }

    /**
     * Normaliza un teléfono a solo dígitos y el + inicial.
     * Ejemplo: "+34 612 345 678" → "+34612345678"
     */
    protected static function normalizePhone(string $phone): string
    {
        $normalized = preg_replace('/[^\d+]/', '', $phone);
        if (str_contains($normalized, '+')) {
            $normalized = '+' . preg_replace('/[^\d]/', '', $normalized);
        }
        return $normalized;
    }
}
