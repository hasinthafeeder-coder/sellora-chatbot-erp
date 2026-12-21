<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\CreditLedgerEntryType;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingCreditLedgerEntry extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'entry_type',
        'amount',
        'currency',
        'allocation_id',
        'reservation_id',
        'idempotency_key',
        'reason',
        'actor_user_id',
        'metadata',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'entry_type' => CreditLedgerEntryType::class,
            'amount' => 'decimal:2',
            'metadata' => 'array',
            'occurred_at' => 'datetime',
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

    public function allocation(): BelongsTo
    {
        return $this->belongsTo(BillingCreditAllocation::class, 'allocation_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(BillingCreditReservation::class, 'reservation_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
