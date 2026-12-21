<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\BillingPaymentKind;
use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingPaymentPurchase extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'initiated_by_user_id',
        'kind',
        'package_code',
        'status',
        'amount',
        'currency',
        'credit_amount',
        'stripe_price_id',
        'stripe_checkout_session_id',
        'stripe_payment_intent_id',
        'stripe_subscription_id',
        'stripe_customer_id',
        'stripe_invoice_id',
        'idempotency_key',
        'checkout_created_at',
        'paid_at',
        'fulfilled_at',
        'failed_at',
        'cancelled_at',
        'expired_at',
        'refunded_at',
        'disputed_at',
        'credit_allocation_id',
        'billing_subscription_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'kind' => BillingPaymentKind::class,
            'status' => BillingPaymentStatus::class,
            'amount' => 'decimal:2',
            'credit_amount' => 'decimal:2',
            'checkout_created_at' => 'datetime',
            'paid_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'failed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
            'refunded_at' => 'datetime',
            'disputed_at' => 'datetime',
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

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    public function creditAllocation(): BelongsTo
    {
        return $this->belongsTo(BillingCreditAllocation::class, 'credit_allocation_id');
    }

    public function billingSubscription(): BelongsTo
    {
        return $this->belongsTo(BillingSubscription::class, 'billing_subscription_id');
    }
}
