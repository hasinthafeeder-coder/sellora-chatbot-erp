<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiCostReconciliationRecord extends Model
{
    protected $fillable = [
        'business_id',
        'provider_usage_attempt_id',
        'idempotency_key',
        'estimated_cost_lkr',
        'reconciled_cost_lkr',
        'difference_lkr',
        'status',
        'reason',
        'recorded_by_user_id',
        'metadata',
        'reconciled_at',
    ];

    protected function casts(): array
    {
        return [
            'estimated_cost_lkr' => 'decimal:2',
            'reconciled_cost_lkr' => 'decimal:2',
            'difference_lkr' => 'decimal:2',
            'metadata' => 'array',
            'reconciled_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AiProviderUsageAttempt::class, 'provider_usage_attempt_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
