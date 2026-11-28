<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'product_id',
        'variant',
        'quantity',
        'price',
        'product_name',
        'product_image',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'price' => 'decimal:2',
    ];

    public const VARIANT_LABELS = [
        'painted'   => 'Pintada a mano',
        'unpainted' => 'Sin pintar',
    ];

    public static function labelForVariant(?string $variant): ?string
    {
        return self::VARIANT_LABELS[$variant] ?? null;
    }

    public function variantLabel(): ?string
    {
        return self::labelForVariant($this->variant);
    }

    /**
     * Relación con el pedido
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Relación con el producto
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Obtener el subtotal del item
     */
    public function getSubtotalAttribute(): float
    {
        return $this->quantity * $this->price;
    }
}
