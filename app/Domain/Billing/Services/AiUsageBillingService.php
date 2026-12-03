<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageLedgerEventType;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\AiUsageBillingPeriodSummary;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Records eligible AI usage and applies monthly allowance + extra-usage accounting.
 *
 * Billable point (proposed, pending business approval):
 * a customer-visible assistant message persisted after successful AI generation.
 *
 * Idempotency identity: tenant-scoped (business_id, idempotency_key).
 * For AI replies: ai_reply:{assistant_message_id}.
 */
class AiUsageBillingService
{
    public function __construct(
        private readonly BillingPlanService $plans,
        private readonly BillingPeriodResolver $periods,
        private readonly AiUsageEligibilityService $eligibility,
    ) {}

    /**
     * Record usage for a successfully persisted assistant reply, if eligible.
     */
    public function recordSuccessfulAiReply(Business $business, Message $assistantMessage): AiUsageLedgerEntry
    {
        $this->assertMessageBelongsToBusiness($business, $assistantMessage);

        if (! $this->isEligibleSuccessfulAiReply($assistantMessage)) {
            return $this->recordSkippedIneligible(
                business: $business,
                idempotencyKey: $this->aiReplyIdempotencyKey((int) $assistantMessage->id),
                message: $assistantMessage,
                reason: 'message_not_eligible_successful_ai_reply',
            );
        }

        return $this->recordUsageEvent(
            business: $business,
            idempotencyKey: $this->aiReplyIdempotencyKey((int) $assistantMessage->id),
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: $assistantMessage->created_at ?? now(),
            sourceMessageId: (int) $assistantMessage->id,
            sourceConversationId: (int) $assistantMessage->conversation_id,
            diagnostic: [
                'eligibility' => 'successful_ai_reply',
                'request_id' => $assistantMessage->metadata['request_id'] ?? null,
                'provider' => $assistantMessage->metadata['provider'] ?? null,
                'model' => $assistantMessage->metadata['model'] ?? null,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $diagnostic
     */
    public function recordUsageEvent(
        Business $business,
        string $idempotencyKey,
        BillingUnit $billingUnit,
        string $sourceEventType,
        int $quantity,
        DateTimeInterface $usageAt,
        ?int $sourceMessageId = null,
        ?int $sourceConversationId = null,
        array $diagnostic = [],
    ): AiUsageLedgerEntry {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Usage quantity must be a positive integer.');
        }

        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Idempotency key is required.');
        }

        $existing = $this->findByIdempotency($business, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        $safeDiagnostic = $this->sanitizeDiagnostic($diagnostic);

        try {
            return DB::transaction(function () use (
                $business,
                $idempotencyKey,
                $billingUnit,
                $sourceEventType,
                $quantity,
                $usageAt,
                $sourceMessageId,
                $sourceConversationId,
                $safeDiagnostic,
            ): AiUsageLedgerEntry {
                $existing = $this->findByIdempotency($business, $idempotencyKey, lock: true);
                if ($existing !== null) {
                    return $existing;
                }

                $period = $this->periods->resolve($business, $usageAt);
                $plan = $this->plans->currentActivePlan($business, $usageAt);

                if ($plan === null) {
                    $assignment = $this->plans->currentAssignment($business, $usageAt);
                    $outcome = ($assignment !== null && $assignment->plan !== null && ! $assignment->plan->is_active)
                        ? UsageProcessingOutcome::SkippedInactivePlan
                        : UsageProcessingOutcome::SkippedNoPlan;

                    $entry = AiUsageLedgerEntry::query()->create([
                        'business_id' => $business->id,
                        'period_key' => $period['period_key'],
                        'period_starts_at' => $period['period_starts_at'],
                        'period_ends_at' => $period['period_ends_at'],
                        'idempotency_key' => $idempotencyKey,
                        'event_type' => UsageLedgerEventType::Usage,
                        'billing_unit' => $billingUnit,
                        'source_event_type' => $sourceEventType,
                        'source_message_id' => $sourceMessageId,
                        'source_conversation_id' => $sourceConversationId,
                        'quantity' => $quantity,
                        'usage_recorded_at' => CarbonImmutable::instance($usageAt)->utc(),
                        'billing_plan_id' => $assignment?->billing_plan_id,
                        'plan_code_snapshot' => $assignment?->plan?->code,
                        'included_allowance_snapshot' => null,
                        'extra_unit_rate_snapshot' => null,
                        'currency_snapshot' => null,
                        'included_units_consumed' => 0,
                        'extra_billable_units' => 0,
                        'extra_charge_amount' => Money::zero(),
                        'processing_outcome' => $outcome,
                        'diagnostic_metadata' => array_merge($safeDiagnostic, [
                            'skip_reason' => $outcome->value,
                        ]),
                    ]);

                    $summary = $this->lockOrCreateSummary($business, $period, null);
                    $summary->unconfigured_skipped_units = (int) $summary->unconfigured_skipped_units + $quantity;
                    $summary->save();

                    return $entry;
                }

                if ($plan->billing_unit !== $billingUnit) {
                    return $this->createIneligibleEntry(
                        business: $business,
                        period: $period,
                        idempotencyKey: $idempotencyKey,
                        billingUnit: $billingUnit,
                        sourceEventType: $sourceEventType,
                        quantity: $quantity,
                        usageAt: $usageAt,
                        sourceMessageId: $sourceMessageId,
                        sourceConversationId: $sourceConversationId,
                        plan: $plan,
                        diagnostic: array_merge($safeDiagnostic, [
                            'skip_reason' => 'billing_unit_mismatch',
                            'plan_billing_unit' => $plan->billing_unit->value,
                        ]),
                    );
                }

                $summary = $this->lockOrCreateSummary($business, $period, $plan);
                $accounting = $this->allocateAgainstAllowance(
                    quantity: $quantity,
                    includedAllowance: (int) $summary->included_allowance,
                    alreadyConsumed: (int) $summary->included_units_consumed,
                    extraUnitRate: (string) $plan->extra_unit_rate,
                );

                // Defense in depth for hard-capped plans: never record past included
                // allowance when extra_unit_rate is 0.00 (closes pre-flight race windows).
                $extraRate = Money::of($plan->extra_unit_rate, 'Extra usage rate');
                if (
                    $accounting['extra_billable_units'] > 0
                    && Money::compare($extraRate, Money::zero()) === 0
                ) {
                    return $this->createIneligibleEntry(
                        business: $business,
                        period: $period,
                        idempotencyKey: $idempotencyKey,
                        billingUnit: $billingUnit,
                        sourceEventType: $sourceEventType,
                        quantity: $quantity,
                        usageAt: $usageAt,
                        sourceMessageId: $sourceMessageId,
                        sourceConversationId: $sourceConversationId,
                        plan: $plan,
                        diagnostic: array_merge($safeDiagnostic, [
                            'skip_reason' => 'hard_capped_allowance_exhausted',
                            'remaining_allowance_at_record' => max(
                                0,
                                (int) $summary->included_allowance - (int) $summary->included_units_consumed
                            ),
                        ]),
                    );
                }

                $entry = AiUsageLedgerEntry::query()->create([
                    'business_id' => $business->id,
                    'period_key' => $period['period_key'],
                    'period_starts_at' => $period['period_starts_at'],
                    'period_ends_at' => $period['period_ends_at'],
                    'idempotency_key' => $idempotencyKey,
                    'event_type' => UsageLedgerEventType::Usage,
                    'billing_unit' => $billingUnit,
                    'source_event_type' => $sourceEventType,
                    'source_message_id' => $sourceMessageId,
                    'source_conversation_id' => $sourceConversationId,
                    'quantity' => $quantity,
                    'usage_recorded_at' => CarbonImmutable::instance($usageAt)->utc(),
                    'billing_plan_id' => $plan->id,
                    'plan_code_snapshot' => $plan->code,
                    'included_allowance_snapshot' => (int) $plan->included_units,
                    'extra_unit_rate_snapshot' => $extraRate,
                    'currency_snapshot' => $plan->currency,
                    'included_units_consumed' => $accounting['included_units_consumed'],
                    'extra_billable_units' => $accounting['extra_billable_units'],
                    'extra_charge_amount' => $accounting['extra_charge_amount'],
                    'processing_outcome' => UsageProcessingOutcome::Recorded,
                    'diagnostic_metadata' => $safeDiagnostic,
                ]);

                $summary->billing_plan_id = $plan->id;
                $summary->currency = $plan->currency;
                $summary->included_allowance = (int) $plan->included_units;
                $summary->total_eligible_units = (int) $summary->total_eligible_units + $quantity;
                $summary->included_units_consumed = (int) $summary->included_units_consumed + $accounting['included_units_consumed'];
                $summary->extra_billable_units = (int) $summary->extra_billable_units + $accounting['extra_billable_units'];
                $summary->estimated_extra_charges = Money::add(
                    (string) $summary->estimated_extra_charges,
                    $accounting['extra_charge_amount'],
                );
                $summary->save();

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = $this->findByIdempotency($business, $idempotencyKey);
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Usage ledger unique constraint violated but entry was not found.');
        } catch (\Throwable $e) {
            Log::warning('billing.usage.record_failed', [
                'business_id' => $business->id,
                'idempotency_key' => $idempotencyKey,
                'error_class' => class_basename($e),
            ]);

            throw $e;
        }
    }

    /**
     * Append-only reversal of a recorded usage entry.
     */
    public function reverseUsage(
        Business $business,
        AiUsageLedgerEntry $original,
        string $idempotencyKey,
        ?string $reason = null,
    ): AiUsageLedgerEntry {
        if ((int) $original->business_id !== (int) $business->id) {
            throw new BillingException('Ledger entry does not belong to this business.');
        }

        if ($original->event_type !== UsageLedgerEventType::Usage
            || $original->processing_outcome !== UsageProcessingOutcome::Recorded
        ) {
            throw new BillingException('Only recorded usage entries can be reversed.');
        }

        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Idempotency key is required.');
        }

        $existing = $this->findByIdempotency($business, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($business, $original, $idempotencyKey, $reason): AiUsageLedgerEntry {
                $existing = $this->findByIdempotency($business, $idempotencyKey, lock: true);
                if ($existing !== null) {
                    return $existing;
                }

                $already = AiUsageLedgerEntry::query()
                    ->where('business_id', $business->id)
                    ->where('reverses_ledger_entry_id', $original->id)
                    ->where('event_type', UsageLedgerEventType::Reversal->value)
                    ->lockForUpdate()
                    ->first();

                if ($already !== null) {
                    return $already;
                }

                $period = [
                    'period_key' => $original->period_key,
                    'period_starts_at' => $original->period_starts_at,
                    'period_ends_at' => $original->period_ends_at,
                ];

                $summary = $this->lockOrCreateSummary(
                    $business,
                    $period,
                    $original->plan,
                );

                $charge = Money::of($original->extra_charge_amount, 'Reversal charge');

                $entry = AiUsageLedgerEntry::query()->create([
                    'business_id' => $business->id,
                    'period_key' => $original->period_key,
                    'period_starts_at' => $original->period_starts_at,
                    'period_ends_at' => $original->period_ends_at,
                    'idempotency_key' => $idempotencyKey,
                    'event_type' => UsageLedgerEventType::Reversal,
                    'billing_unit' => $original->billing_unit,
                    'source_event_type' => 'reversal',
                    'source_message_id' => $original->source_message_id,
                    'source_conversation_id' => $original->source_conversation_id,
                    'quantity' => -1 * abs((int) $original->quantity),
                    'usage_recorded_at' => now()->utc(),
                    'billing_plan_id' => $original->billing_plan_id,
                    'plan_code_snapshot' => $original->plan_code_snapshot,
                    'included_allowance_snapshot' => $original->included_allowance_snapshot,
                    'extra_unit_rate_snapshot' => $original->extra_unit_rate_snapshot,
                    'currency_snapshot' => $original->currency_snapshot,
                    'included_units_consumed' => 0,
                    'extra_billable_units' => 0,
                    'extra_charge_amount' => Money::zero(),
                    'processing_outcome' => UsageProcessingOutcome::Reversed,
                    'diagnostic_metadata' => $this->sanitizeDiagnostic([
                        'reversal_of' => $original->id,
                        'reason' => $reason,
                        'restored_included_units' => (int) $original->included_units_consumed,
                        'restored_extra_units' => (int) $original->extra_billable_units,
                        'restored_extra_charge' => $charge,
                    ]),
                    'reverses_ledger_entry_id' => $original->id,
                ]);

                $summary->total_eligible_units = max(
                    0,
                    (int) $summary->total_eligible_units - abs((int) $original->quantity)
                );
                $summary->included_units_consumed = max(
                    0,
                    (int) $summary->included_units_consumed - (int) $original->included_units_consumed
                );
                $summary->extra_billable_units = max(
                    0,
                    (int) $summary->extra_billable_units - (int) $original->extra_billable_units
                );
                $summary->estimated_extra_charges = $this->subtractMoney(
                    (string) $summary->estimated_extra_charges,
                    $charge,
                );
                $summary->save();

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = $this->findByIdempotency($business, $idempotencyKey);
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Reversal unique constraint violated but entry was not found.');
        }
    }

    /**
     * @return array{
     *     available: bool,
     *     configured: bool,
     *     estimate_label: string,
     *     plan: ?array<string, mixed>,
     *     period: ?array<string, mixed>,
     *     summary: ?array<string, mixed>,
     *     message: ?string,
     *     billing_unit_approval: string
     * }
     */
    public function tenantUsageOverview(Business $business, ?DateTimeInterface $moment = null): array
    {
        $moment = $moment ?? now();
        $period = $this->periods->resolve($business, $moment);
        $assignment = $this->plans->currentAssignment($business, $moment);
        $plan = $this->plans->currentActivePlan($business, $moment);
        $summary = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->where('period_key', $period['period_key'])
            ->first();

        if ($plan === null) {
            $eligibility = $this->eligibility->evaluate($business, $moment);

            return [
                'available' => true,
                'configured' => false,
                'estimate_label' => 'Estimates only — billing is not finalized and no payment is collected here.',
                'plan' => null,
                'period' => [
                    'period_key' => $period['period_key'],
                    'starts_at' => $period['period_starts_at']->toIso8601String(),
                    'ends_at' => $period['period_ends_at']->toIso8601String(),
                    'timezone' => $period['timezone'],
                ],
                'summary' => $summary ? $this->summaryPayload($summary) : null,
                'message' => 'No active billing plan is assigned to this business. Usage is recorded for reconciliation but extra charges are not estimated.',
                'billing_unit_approval' => BillingUnit::SuccessfulAiReply->approvalStatus(),
                'eligibility' => $eligibility,
            ];
        }

        if ($summary === null) {
            $summary = new AiUsageBillingPeriodSummary([
                'business_id' => $business->id,
                'period_key' => $period['period_key'],
                'period_starts_at' => $period['period_starts_at'],
                'period_ends_at' => $period['period_ends_at'],
                'billing_plan_id' => $plan->id,
                'currency' => $plan->currency,
                'included_allowance' => (int) $plan->included_units,
                'total_eligible_units' => 0,
                'included_units_consumed' => 0,
                'extra_billable_units' => 0,
                'estimated_extra_charges' => Money::zero(),
                'unconfigured_skipped_units' => 0,
            ]);
        } else {
            // Display remaining allowance against the currently assigned plan.
            $summary->included_allowance = (int) $plan->included_units;
            $summary->currency = $plan->currency;
            $summary->billing_plan_id = $plan->id;
        }

        return [
            'available' => true,
            'configured' => true,
            'estimate_label' => 'Estimated extra-usage charges only — not an invoice and not collected automatically.',
            'plan' => [
                'id' => $plan->id,
                'code' => $plan->code,
                'name' => $plan->name,
                'billing_unit' => $plan->billing_unit->value,
                'billing_unit_label' => $plan->billing_unit->label(),
                'included_units' => (int) $plan->included_units,
                'extra_unit_rate' => (string) $plan->extra_unit_rate,
                'currency' => $plan->currency,
                'assigned_from' => $assignment?->effective_from?->toIso8601String(),
            ],
            'period' => [
                'period_key' => $period['period_key'],
                'starts_at' => $period['period_starts_at']->toIso8601String(),
                'ends_at' => $period['period_ends_at']->toIso8601String(),
                'timezone' => $period['timezone'],
            ],
            'summary' => $this->summaryPayload($summary),
            'message' => null,
            'billing_unit_approval' => $plan->billing_unit->approvalStatus(),
            'eligibility' => $this->eligibility->evaluate($business, $moment),
        ];
    }

    /**
     * @return LengthAwarePaginator<int, AiUsageLedgerEntry>
     */
    public function paginateLedgerForBusiness(
        Business $business,
        ?string $periodKey = null,
        int $perPage = 25,
    ): LengthAwarePaginator {
        return AiUsageLedgerEntry::query()
            ->where('business_id', $business->id)
            ->when($periodKey !== null && $periodKey !== '', fn ($q) => $q->where('period_key', $periodKey))
            ->orderByDesc('usage_recorded_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return LengthAwarePaginator<int, AiUsageLedgerEntry>
     */
    public function paginateLedgerForAdmin(
        ?int $businessId = null,
        ?string $periodKey = null,
        int $perPage = 25,
    ): LengthAwarePaginator {
        return AiUsageLedgerEntry::query()
            ->with(['business', 'plan'])
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->when($periodKey !== null && $periodKey !== '', fn ($q) => $q->where('period_key', $periodKey))
            ->orderByDesc('usage_recorded_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function periodSummaryForBusiness(Business $business, string $periodKey): ?AiUsageBillingPeriodSummary
    {
        return AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->where('period_key', $periodKey)
            ->first();
    }

    public function aiReplyIdempotencyKey(int $assistantMessageId): string
    {
        return 'ai_reply:'.$assistantMessageId;
    }

    public function isEligibleSuccessfulAiReply(Message $message): bool
    {
        if ($message->role !== 'assistant') {
            return false;
        }

        if ($message->visibility !== MessageVisibility::Customer) {
            return false;
        }

        $metadata = $message->metadata ?? [];

        if (($metadata['ai_suppressed'] ?? false) === true) {
            return false;
        }

        if (($metadata['outcome'] ?? null) !== 'success') {
            return false;
        }

        return true;
    }

    /**
     * @param  array{
     *     period_key: string,
     *     period_starts_at: \DateTimeInterface,
     *     period_ends_at: \DateTimeInterface
     * }  $period
     */
    private function lockOrCreateSummary(
        Business $business,
        array $period,
        ?BillingPlan $plan,
    ): AiUsageBillingPeriodSummary {
        $summary = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->where('period_key', $period['period_key'])
            ->lockForUpdate()
            ->first();

        if ($summary === null) {
            try {
                // Nested transaction → savepoint so a concurrent unique violation
                // does not abort the outer usage-accounting transaction on PostgreSQL.
                $summary = DB::transaction(function () use ($business, $period, $plan) {
                    return AiUsageBillingPeriodSummary::query()->create([
                        'business_id' => $business->id,
                        'period_key' => $period['period_key'],
                        'period_starts_at' => $period['period_starts_at'],
                        'period_ends_at' => $period['period_ends_at'],
                        'billing_plan_id' => $plan?->id,
                        'currency' => $plan?->currency,
                        'included_allowance' => $plan !== null ? (int) $plan->included_units : 0,
                        'total_eligible_units' => 0,
                        'included_units_consumed' => 0,
                        'extra_billable_units' => 0,
                        'estimated_extra_charges' => Money::zero(),
                        'unconfigured_skipped_units' => 0,
                    ]);
                });
            } catch (UniqueConstraintViolationException) {
                // Concurrent first-write of the same period summary.
                $summary = AiUsageBillingPeriodSummary::query()
                    ->where('business_id', $business->id)
                    ->where('period_key', $period['period_key'])
                    ->lockForUpdate()
                    ->first();

                if ($summary === null) {
                    throw new BillingException('Period summary unique constraint violated but row was not found.');
                }
            }
        }

        if ($plan !== null) {
            $summary->billing_plan_id = $plan->id;
            $summary->currency = $plan->currency;
            $summary->included_allowance = (int) $plan->included_units;
        }

        return $summary;
    }

    /**
     * @return array{
     *     included_units_consumed: int,
     *     extra_billable_units: int,
     *     extra_charge_amount: string
     * }
     */
    private function allocateAgainstAllowance(
        int $quantity,
        int $includedAllowance,
        int $alreadyConsumed,
        string $extraUnitRate,
    ): array {
        $remaining = max(0, $includedAllowance - $alreadyConsumed);
        $fromAllowance = min($quantity, $remaining);
        $extra = $quantity - $fromAllowance;
        $rate = Money::of($extraUnitRate, 'Extra usage rate');

        $charge = $extra > 0
            ? (string) BigDecimal::of($rate)
                ->multipliedBy($extra)
                ->toScale(Money::SCALE, RoundingMode::HalfUp)
            : Money::zero();

        return [
            'included_units_consumed' => $fromAllowance,
            'extra_billable_units' => $extra,
            'extra_charge_amount' => $charge,
        ];
    }

    private function findByIdempotency(
        Business $business,
        string $idempotencyKey,
        bool $lock = false,
    ): ?AiUsageLedgerEntry {
        $query = AiUsageLedgerEntry::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $idempotencyKey);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @param  array{
     *     period_key: string,
     *     period_starts_at: \DateTimeInterface,
     *     period_ends_at: \DateTimeInterface
     * }  $period
     * @param  array<string, mixed>  $diagnostic
     */
    private function createIneligibleEntry(
        Business $business,
        array $period,
        string $idempotencyKey,
        BillingUnit $billingUnit,
        string $sourceEventType,
        int $quantity,
        DateTimeInterface $usageAt,
        ?int $sourceMessageId,
        ?int $sourceConversationId,
        ?BillingPlan $plan,
        array $diagnostic,
    ): AiUsageLedgerEntry {
        return AiUsageLedgerEntry::query()->create([
            'business_id' => $business->id,
            'period_key' => $period['period_key'],
            'period_starts_at' => $period['period_starts_at'],
            'period_ends_at' => $period['period_ends_at'],
            'idempotency_key' => $idempotencyKey,
            'event_type' => UsageLedgerEventType::Usage,
            'billing_unit' => $billingUnit,
            'source_event_type' => $sourceEventType,
            'source_message_id' => $sourceMessageId,
            'source_conversation_id' => $sourceConversationId,
            'quantity' => $quantity,
            'usage_recorded_at' => CarbonImmutable::instance($usageAt)->utc(),
            'billing_plan_id' => $plan?->id,
            'plan_code_snapshot' => $plan?->code,
            'included_allowance_snapshot' => $plan?->included_units,
            'extra_unit_rate_snapshot' => $plan !== null ? Money::of($plan->extra_unit_rate) : null,
            'currency_snapshot' => $plan?->currency,
            'included_units_consumed' => 0,
            'extra_billable_units' => 0,
            'extra_charge_amount' => Money::zero(),
            'processing_outcome' => UsageProcessingOutcome::SkippedIneligible,
            'diagnostic_metadata' => $diagnostic,
        ]);
    }

    private function recordSkippedIneligible(
        Business $business,
        string $idempotencyKey,
        Message $message,
        string $reason,
    ): AiUsageLedgerEntry {
        $existing = $this->findByIdempotency($business, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        $period = $this->periods->resolve($business, $message->created_at ?? now());

        try {
            return AiUsageLedgerEntry::query()->create([
                'business_id' => $business->id,
                'period_key' => $period['period_key'],
                'period_starts_at' => $period['period_starts_at'],
                'period_ends_at' => $period['period_ends_at'],
                'idempotency_key' => $idempotencyKey,
                'event_type' => UsageLedgerEventType::Usage,
                'billing_unit' => BillingUnit::SuccessfulAiReply,
                'source_event_type' => 'assistant_message',
                'source_message_id' => $message->id,
                'source_conversation_id' => $message->conversation_id,
                'quantity' => 0,
                'usage_recorded_at' => ($message->created_at ?? now())->utc(),
                'billing_plan_id' => null,
                'included_units_consumed' => 0,
                'extra_billable_units' => 0,
                'extra_charge_amount' => Money::zero(),
                'processing_outcome' => UsageProcessingOutcome::SkippedIneligible,
                'diagnostic_metadata' => ['skip_reason' => $reason],
            ]);
        } catch (UniqueConstraintViolationException) {
            $replay = $this->findByIdempotency($business, $idempotencyKey);
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Ineligible usage unique constraint violated but entry was not found.');
        }
    }

    private function assertMessageBelongsToBusiness(Business $business, Message $message): void
    {
        $message->loadMissing('conversation');

        if ($message->conversation === null
            || (int) $message->conversation->business_id !== (int) $business->id
        ) {
            throw new BillingException('Message does not belong to this business.');
        }
    }

    /**
     * @param  array<string, mixed>  $diagnostic
     * @return array<string, mixed>
     */
    private function sanitizeDiagnostic(array $diagnostic): array
    {
        $blocked = [
            'token', 'access_token', 'refresh_token', 'secret', 'password',
            'authorization', 'api_key', 'content', 'message_body', 'credentials',
        ];

        $clean = [];
        foreach ($diagnostic as $key => $value) {
            $normalized = strtolower((string) $key);
            foreach ($blocked as $needle) {
                if (str_contains($normalized, $needle)) {
                    continue 2;
                }
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            } elseif (is_array($value)) {
                $clean[$key] = $this->sanitizeDiagnostic($value);
            }
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryPayload(AiUsageBillingPeriodSummary $summary): array
    {
        return [
            'period_key' => $summary->period_key,
            'included_allowance' => (int) $summary->included_allowance,
            'total_eligible_units' => (int) $summary->total_eligible_units,
            'included_units_consumed' => (int) $summary->included_units_consumed,
            'remaining_allowance' => $summary->remainingAllowance(),
            'extra_billable_units' => (int) $summary->extra_billable_units,
            'estimated_extra_charges' => Money::of(
                ($summary->estimated_extra_charges === null || $summary->estimated_extra_charges === '')
                    ? '0'
                    : $summary->estimated_extra_charges,
                'Estimated extra charges'
            ),
            'unconfigured_skipped_units' => (int) $summary->unconfigured_skipped_units,
            'currency' => $summary->currency,
        ];
    }

    private function subtractMoney(string $left, string $right): string
    {
        $result = BigDecimal::of($left)
            ->minus(BigDecimal::of($right))
            ->toScale(Money::SCALE, RoundingMode::HalfUp);

        if ($result->isNegative()) {
            return Money::zero();
        }

        return (string) $result;
    }
}
