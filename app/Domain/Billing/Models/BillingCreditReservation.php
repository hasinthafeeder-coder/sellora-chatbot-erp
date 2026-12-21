<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\CreditReservationStatus;
use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingCreditReservation extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'idempotency_key',
        'reserved_amount',
        'settled_amount',
        'released_amount',
        'currency',
        'status',
        'provider',
        'model',
        'modality',
        'reserved_at',
        'settled_at',
        'released_at',
        'expires_at',
        'allocation_holds',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'reserved_amount' => 'decimal:2',
            'settled_amount' => 'decimal:2',
            'released_amount' => 'decimal:2',
            'status' => CreditReservationStatus::class,
            'reserved_at' => 'datetime',
            'settled_at' => 'datetime',
            'released_at' => 'datetime',
            'expires_at' => 'datetime',
            'allocation_holds' => 'array',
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

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(BillingCreditLedgerEntry::class, 'reservation_id');
    }
}
