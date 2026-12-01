<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageLedgerEventType;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable usage ledger row. Corrections use reversal/adjustment events.
 */
class AiUsageLedgerEntry extends Model
{
    protected $fillable = [
        'business_id',
        'period_key',
        'period_starts_at',
        'period_ends_at',
        'idempotency_key',
        'event_type',
        'billing_unit',
        'source_event_type',
        'source_message_id',
        'source_conversation_id',
        'quantity',
        'usage_recorded_at',
        'billing_plan_id',
        'plan_code_snapshot',
        'included_allowance_snapshot',
        'extra_unit_rate_snapshot',
        'currency_snapshot',
        'included_units_consumed',
        'extra_billable_units',
        'extra_charge_amount',
        'processing_outcome',
        'diagnostic_metadata',
        'reverses_ledger_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
            'usage_recorded_at' => 'datetime',
            'event_type' => UsageLedgerEventType::class,
            'billing_unit' => BillingUnit::class,
            'processing_outcome' => UsageProcessingOutcome::class,
            'quantity' => 'integer',
            'included_allowance_snapshot' => 'integer',
            'included_units_consumed' => 'integer',
            'extra_billable_units' => 'integer',
            'diagnostic_metadata' => 'array',
        ];
    }

    /**
     * Nullable rate snapshot — preserve null; otherwise enforce DECIMAL(12,2) scale.
     */
    protected function extraUnitRateSnapshot(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                return Money::of($value, 'Extra unit rate snapshot');
            },
            set: function (mixed $value): ?string {
                if ($value === null || $value === '') {
                    return null;
                }

                return Money::of($value, 'Extra unit rate snapshot');
            },
        );
    }

    protected function extraChargeAmount(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): string => Money::of(
                ($value === null || $value === '') ? '0' : $value,
                'Extra charge amount'
            ),
            set: fn (mixed $value): string => Money::of(
                ($value === null || $value === '') ? '0' : $value,
                'Extra charge amount'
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

    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_ledger_entry_id');
    }
}
