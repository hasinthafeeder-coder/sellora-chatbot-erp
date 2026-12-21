<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingLowCreditNotification extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'threshold_key',
        'cycle_key',
        'threshold_percent',
        'allowance_amount',
        'consumed_amount',
        'channel',
        'delivery_status',
        'notified_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'threshold_percent' => 'decimal:2',
            'allowance_amount' => 'decimal:2',
            'consumed_amount' => 'decimal:2',
            'notified_at' => 'datetime',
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
}
