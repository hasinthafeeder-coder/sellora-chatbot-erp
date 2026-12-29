<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A signature-verified PayHere notification and how Sellora processed it.
 */
class PayHereNotification extends Model
{
    public const KIND_INITIAL = 'initial';

    public const KIND_RENEWAL = 'renewal';

    public const KIND_LIFECYCLE = 'lifecycle';

    public const KIND_UNKNOWN = 'unknown';

    public const OUTCOME_APPLIED = 'applied';

    public const OUTCOME_RECORDED = 'recorded';

    public const OUTCOME_IGNORED = 'ignored';

    public const OUTCOME_REJECTED = 'rejected';

    public const OUTCOME_HELD = 'held_for_review';

    public const OUTCOME_DEFERRED = 'deferred';

    public const OUTCOME_RESOLVED = 'resolved_by_admin';

    protected $table = 'billing_payhere_notifications';

    protected $fillable = [
        'dedupe_key',
        'agreement_id',
        'business_id',
        'billing_owner_id',
        'order_id',
        'payhere_payment_id',
        'payhere_subscription_id',
        'message_type',
        'status_code',
        'status_message',
        'kind',
        'expected_amount',
        'expected_currency',
        'confirmed_amount',
        'confirmed_currency',
        'signature_verified',
        'outcome',
        'outcome_reason',
        'payment_method',
        'item_rec_status',
        'item_rec_date_next',
        'item_rec_install_paid',
        'billing_subscription_id',
        'reversed_at',
        'received_at',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'expected_amount' => 'decimal:2',
            'confirmed_amount' => 'decimal:2',
            'signature_verified' => 'boolean',
            'item_rec_status' => 'integer',
            'item_rec_date_next' => 'date',
            'item_rec_install_paid' => 'integer',
            'reversed_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(PayHereAgreement::class, 'agreement_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function billingSubscription(): BelongsTo
    {
        return $this->belongsTo(BillingSubscription::class, 'billing_subscription_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status_code) {
            2 => 'success',
            0 => 'pending',
            -1 => 'cancelled',
            -2 => 'failed',
            -3 => 'charged back',
            default => 'unknown',
        };
    }
}
