<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class Order extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_number',
        'user_id',
        'status',
        'payment_status',
        'stock_deducted',
        'stripe_session_id',
        'payment_intent',
        'tracking_number',
        'shipping_carrier',
        'shipped_at',
        'total',
        'shipping_info',
        'shipping_method',
        'discount_code',
        'discount_amount',
        'guest_email',
        'notes',
        'terms_accepted_at',
    ];

    protected $hidden = [
        'guest_token_hash',
    ];

    protected $casts = [
        'total' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'stock_deducted' => 'boolean',
        'shipping_info' => 'array',
        'shipping_method' => 'array',
        'shipped_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
    ];

    public const GUEST_LINK_TTL_DAYS = 90;

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->order_number)) {
                do {
                    $candidate = strtoupper(Str::random(8));
                } while (self::where('order_number', $candidate)->exists());
                $order->order_number = $candidate;
            }
        });
    }

    /**
     * Relación con el usuario
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Relación con los items del pedido
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Scope para filtrar por usuario
     */
    public function scopeForUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope para filtrar por estado
     */
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    public function customerEmail(): ?string
    {
        return $this->isGuest() ? $this->guest_email : $this->user?->email;
    }

    public function customerName(): ?string
    {
        return $this->user?->first_name ?? ($this->shipping_info['fullName'] ?? null);
    }

    public function issueGuestToken(): string
    {
        $token = Str::random(64);
        $this->forceFill(['guest_token_hash' => hash('sha256', $token)])->save();

        return $token;
    }

    public function matchesGuestToken(?string $token): bool
    {
        return $this->isGuest()
            && is_string($token)
            && $this->guest_token_hash !== null
            && hash_equals($this->guest_token_hash, hash('sha256', $token));
    }

    public function guestTrackingPath(): string
    {
        $signed = URL::temporarySignedRoute(
            'guest-orders.show',
            now()->addDays(self::GUEST_LINK_TTL_DAYS),
            ['order' => $this->id],
            absolute: false
        );

        return '/order-tracking/' . $this->id . '?' . parse_url($signed, PHP_URL_QUERY);
    }

    public function customerOrderUrl(): string
    {
        $base = rtrim(config('app.frontend_url'), '/');

        return $this->isGuest()
            ? $base . $this->guestTrackingPath()
            : $base . '/orders/' . $this->id;
    }

    public function notifyCustomer(BaseNotification $notification): void
    {
        if ($this->user) {
            $this->user->notify($notification);
        } elseif ($this->guest_email) {
            Notification::route('mail', $this->guest_email)->notify($notification);
        }
    }
}
