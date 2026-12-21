<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingReportingDailySummary extends Model
{
    protected $fillable = [
        'business_id',
        'billing_owner_id',
        'summary_date',
        'currency',
        'ai_request_count',
        'text_request_count',
        'image_request_count',
        'audio_request_count',
        'customer_credit_debits',
        'estimated_provider_cost_lkr',
        'reconciled_provider_cost_lkr',
        'incomplete_cost_count',
    ];

    protected function casts(): array
    {
        return [
            'summary_date' => 'date',
            'customer_credit_debits' => 'decimal:2',
            'estimated_provider_cost_lkr' => 'decimal:2',
            'reconciled_provider_cost_lkr' => 'decimal:2',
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
