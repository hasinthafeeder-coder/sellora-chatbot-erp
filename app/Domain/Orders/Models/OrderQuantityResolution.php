<?php

namespace App\Domain\Orders\Models;

use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Append-only LD-5 resolution of never-issued quantity. Never updated or deleted
 * by the app; changes no order status, stock, payment or total.
 */
class OrderQuantityResolution extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'resolved_by_user_id',
        'idempotency_key',
        'occurred_at',
        'reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function resolvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderQuantityResolutionLine::class);
    }
}
