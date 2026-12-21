<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\AiUsageModality;
use App\Domain\Billing\Enums\ProviderCostStatus;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\PlatformConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AiProviderUsageAttempt extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'platform_connection_id',
        'idempotency_key',
        'conversation_id',
        'source_message_id',
        'provider',
        'model',
        'modality',
        'outcome',
        'billable_to_customer',
        'token_usage_source',
        'input_tokens',
        'output_tokens',
        'thinking_tokens',
        'total_tokens',
        'image_units',
        'audio_units',
        'rate_card_version',
        'fx_rate_version',
        'credit_conversion_version',
        'credit_conversion_multiplier',
        'provider_cost_currency',
        'estimated_provider_cost',
        'estimated_provider_cost_lkr',
        'reconciled_provider_cost_lkr',
        'provider_cost_status',
        'customer_credit_debit_lkr',
        'reservation_id',
        'attempt_count',
        'provider_request_id',
        'diagnostic_metadata',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'modality' => AiUsageModality::class,
            'billable_to_customer' => 'boolean',
            'credit_conversion_multiplier' => 'decimal:4',
            'estimated_provider_cost' => 'decimal:2',
            'estimated_provider_cost_lkr' => 'decimal:2',
            'reconciled_provider_cost_lkr' => 'decimal:2',
            'provider_cost_status' => ProviderCostStatus::class,
            'customer_credit_debit_lkr' => 'decimal:2',
            'diagnostic_metadata' => 'array',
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

    public function platformConnection(): BelongsTo
    {
        return $this->belongsTo(PlatformConnection::class, 'platform_connection_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(BillingCreditReservation::class, 'reservation_id');
    }

    public function reconciliation(): HasOne
    {
        return $this->hasOne(AiCostReconciliationRecord::class, 'provider_usage_attempt_id');
    }
}
