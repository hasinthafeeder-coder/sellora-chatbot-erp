<?php

namespace App\Domain\Inventory\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only auditable stock movement.
 * Corrections must be recorded as compensating movements.
 */
class StockMovement extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'business_id',
        'product_variant_id',
        'movement_type',
        'quantity_delta',
        'resulting_quantity',
        'reason',
        'reference',
        'created_by_user_id',
        'idempotency_key',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'movement_type' => StockMovementType::class,
            'quantity_delta' => 'integer',
            'resulting_quantity' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Stock movements are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new LogicException('Stock movements are append-only and cannot be deleted.');
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
