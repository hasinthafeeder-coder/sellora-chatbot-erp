<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\SubscriptionEnquiryStatus;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionEnquiry extends Model
{
    public const PAYMENT_METHOD_MANUAL_BANK_TRANSFER = 'manual_bank_transfer';

    protected $fillable = [
        'reference',
        'status',
        'plan_code',
        'plan_name',
        'quoted_amount',
        'currency',
        'full_name',
        'business_name',
        'email',
        'contact_number',
        'estimated_requirements',
        'message',
        'duplicate_fingerprint',
        'submitted_by_user_id',
        'submitted_business_id',
        'business_id',
    ];

    protected $hidden = ['evidence_path'];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionEnquiryStatus::class,
            'quoted_amount' => 'decimal:2',
            'verified_amount' => 'decimal:2',
            'contacted_at' => 'datetime',
            'bank_transfer_requested_at' => 'datetime',
            'payment_evidence_received_at' => 'datetime',
            'payment_verified_at' => 'datetime',
            'activated_at' => 'datetime',
            'rejected_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function submittedBusiness(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'submitted_business_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_admin_user_id');
    }

    public function paymentVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_verified_by_user_id');
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_user_id');
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(BillingSubscription::class, 'billing_subscription_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEnquiryEvent::class)->orderBy('created_at')->orderBy('id');
    }
}
