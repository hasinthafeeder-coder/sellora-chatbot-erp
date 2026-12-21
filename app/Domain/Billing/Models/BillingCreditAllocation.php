<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingCreditAllocation extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'source',
        'original_amount',
        'remaining_amount',
        'currency',
        'allocated_at',
        'expires_at',
        'idempotency_key',
        'purchase_reference',
        'is_restricted',
        'allocated_by_user_id',
        'reason',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'source' => CreditAllocationSource::class,
            'original_amount' => 'decimal:2',
            'remaining_amount' => 'decimal:2',
            'allocated_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_restricted' => 'boolean',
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

    public function allocatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allocated_by_user_id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(BillingCreditLedgerEntry::class, 'allocation_id');
    }
}
