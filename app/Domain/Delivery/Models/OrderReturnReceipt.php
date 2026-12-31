<?php

namespace App\Domain\Delivery\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Append-only LD-13 return receipt after a failed delivery.
 * Never updated or deleted by the app.
 */
class OrderReturnReceipt extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'order_delivery_outcome_id',
        'recorded_by_user_id',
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

    public function failedOutcome(): BelongsTo
    {
        return $this->belongsTo(OrderDeliveryOutcome::class, 'order_delivery_outcome_id');
    }

    public function recordedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(OrderReturnReceiptLine::class);
    }
}
