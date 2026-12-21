<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingSubscription extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'status',
        'plan_code',
        'price_amount',
        'currency',
        'current_period_starts_at',
        'current_period_ends_at',
        'cancelled_at',
        'suspended_at',
        'idempotency_key',
        'activated_by_user_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status' => BillingSubscriptionStatus::class,
            'price_amount' => 'decimal:2',
            'current_period_starts_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'suspended_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function billingOwner(): BelongsTo
    {
        return $this->belongsTo(BillingOwner::class, 'billing_owner_id');
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_user_id');
    }
}
