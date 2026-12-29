<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayHereAgreement extends Model
{
    protected $table = 'billing_payhere_agreements';

    protected $fillable = [
        'order_id',
        'business_id',
        'billing_owner_id',
        'initiated_by_user_id',
        'plan_code',
        'amount',
        'currency',
        'recurrence',
        'duration',
        'environment',
        'merchant_id',
        'status',
        'payhere_subscription_id',
        'payment_method',
        'installments_paid',
        'next_charge_date',
        'authorized_at',
        'last_payment_at',
        'last_failure_at',
        'last_failure_reason',
        'cancellation_requested_at',
        'cancellation_requested_by_user_id',
        'cancelled_at',
        'stopped_at',
        'completed_at',
        'abandoned_at',
        'requires_admin_action',
        'admin_action_reason',
        'latest_billing_subscription_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status' => PayHereAgreementStatus::class,
            'amount' => 'decimal:2',
            'installments_paid' => 'integer',
            'next_charge_date' => 'date',
            'authorized_at' => 'datetime',
            'last_payment_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'cancellation_requested_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'stopped_at' => 'datetime',
            'completed_at' => 'datetime',
            'abandoned_at' => 'datetime',
            'requires_admin_action' => 'boolean',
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

    public function latestSubscription(): BelongsTo
    {
        return $this->belongsTo(BillingSubscription::class, 'latest_billing_subscription_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(PayHereNotification::class, 'agreement_id');
    }

    public function flagForAdmin(string $reason): void
    {
        $this->requires_admin_action = true;
        $this->admin_action_reason = mb_substr($reason, 0, 255);
    }
}
