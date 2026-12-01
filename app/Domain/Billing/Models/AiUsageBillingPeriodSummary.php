<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiUsageBillingPeriodSummary extends Model
{
    protected $fillable = [
        'business_id',
        'period_key',
        'period_starts_at',
        'period_ends_at',
        'billing_plan_id',
        'currency',
        'included_allowance',
        'total_eligible_units',
        'included_units_consumed',
        'extra_billable_units',
        'estimated_extra_charges',
        'unconfigured_skipped_units',
    ];

    protected function casts(): array
    {
        return [
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
            'included_allowance' => 'integer',
            'total_eligible_units' => 'integer',
            'included_units_consumed' => 'integer',
            'extra_billable_units' => 'integer',
            'unconfigured_skipped_units' => 'integer',
        ];
    }

    /**
     * Keep DECIMAL(12,2) scale on read/write (SQLite may strip trailing zeros).
     */
    protected function estimatedExtraCharges(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): string => Money::of(
                ($value === null || $value === '') ? '0' : $value,
                'Estimated extra charges'
            ),
            set: fn (mixed $value): string => Money::of(
                ($value === null || $value === '') ? '0' : $value,
                'Estimated extra charges'
            ),
        );
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(BillingPlan::class, 'billing_plan_id');
    }

    public function remainingAllowance(): int
    {
        return max(0, (int) $this->included_allowance - (int) $this->included_units_consumed);
    }
}
