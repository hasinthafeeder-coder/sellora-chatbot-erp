<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\UsageLedgerEventType;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\AiUsageBillingPeriodSummary;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reconciles derived period summaries against the immutable usage ledger.
 *
 * Ledger entries are never modified or deleted. Dry-run reports mismatches;
 * repair mode updates only summary aggregates inside a transaction.
 */
class AiUsageBillingReconciliationService
{
    public function __construct(
        private readonly BillingPlanService $plans,
        private readonly BillingPeriodResolver $periods,
    ) {}

    /**
     * @return array{
     *     dry_run: bool,
     *     checked: int,
     *     matched: int,
     *     mismatched: int,
     *     repaired: int,
     *     missing_summary: int,
     *     created_summary: int,
     *     periods: list<array<string, mixed>>
     * }
     */
    public function reconcile(?Business $business = null, ?string $periodKey = null, bool $dryRun = true): array
    {
        $targets = $this->resolveTargets($business, $periodKey);

        $report = [
            'dry_run' => $dryRun,
            'checked' => 0,
            'matched' => 0,
            'mismatched' => 0,
            'repaired' => 0,
            'missing_summary' => 0,
            'created_summary' => 0,
            'periods' => [],
        ];

        foreach ($targets as $target) {
            $result = $this->reconcilePeriod(
                business: $target['business'],
                periodKey: $target['period_key'],
                dryRun: $dryRun,
            );

            $report['checked']++;
            $report['periods'][] = $result;

            if ($result['status'] === 'matched') {
                $report['matched']++;
            } elseif ($result['status'] === 'mismatched') {
                $report['mismatched']++;
            } elseif ($result['status'] === 'repaired') {
                $report['repaired']++;
                $report['mismatched']++;
            } elseif ($result['status'] === 'missing_summary') {
                $report['missing_summary']++;
            } elseif ($result['status'] === 'created_summary') {
                $report['created_summary']++;
                $report['repaired']++;
            }
        }

        Log::info('billing.usage.reconciliation', [
            'dry_run' => $dryRun,
            'business_id' => $business?->id,
            'period_key' => $periodKey,
            'checked' => $report['checked'],
            'mismatched' => $report['mismatched'],
            'repaired' => $report['repaired'],
        ]);

        return $report;
    }

    /**
     * @return array<string, mixed>
     */
    public function reconcilePeriod(Business $business, string $periodKey, bool $dryRun = true): array
    {
        $periodKey = trim($periodKey);
        if ($periodKey === '' || ! preg_match('/^\d{4}-\d{2}$/', $periodKey)) {
            throw new BillingException('Period key must be YYYY-MM.');
        }

        $expected = $this->expectedTotalsFromLedger($business, $periodKey);
        $summary = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->where('period_key', $periodKey)
            ->first();

        if ($summary === null) {
            if ($expected['has_ledger_activity'] === false) {
                return [
                    'business_id' => $business->id,
                    'business_name' => $business->name,
                    'period_key' => $periodKey,
                    'status' => 'matched',
                    'discrepancies' => [],
                    'expected' => $expected['totals'],
                    'actual' => null,
                    'repaired' => false,
                ];
            }

            if ($dryRun) {
                return [
                    'business_id' => $business->id,
                    'business_name' => $business->name,
                    'period_key' => $periodKey,
                    'status' => 'missing_summary',
                    'discrepancies' => ['summary_row_missing'],
                    'expected' => $expected['totals'],
                    'actual' => null,
                    'repaired' => false,
                ];
            }

            $created = $this->repairSummary($business, $periodKey, $expected);

            return [
                'business_id' => $business->id,
                'business_name' => $business->name,
                'period_key' => $periodKey,
                'status' => 'created_summary',
                'discrepancies' => ['summary_row_missing'],
                'expected' => $expected['totals'],
                'actual' => $this->summarySnapshot($created),
                'repaired' => true,
            ];
        }

        $actual = $this->summarySnapshot($summary);
        $discrepancies = $this->diffTotals($expected['totals'], $actual);

        if ($discrepancies === []) {
            return [
                'business_id' => $business->id,
                'business_name' => $business->name,
                'period_key' => $periodKey,
                'status' => 'matched',
                'discrepancies' => [],
                'expected' => $expected['totals'],
                'actual' => $actual,
                'repaired' => false,
            ];
        }

        if ($dryRun) {
            return [
                'business_id' => $business->id,
                'business_name' => $business->name,
                'period_key' => $periodKey,
                'status' => 'mismatched',
                'discrepancies' => $discrepancies,
                'expected' => $expected['totals'],
                'actual' => $actual,
                'repaired' => false,
            ];
        }

        $repaired = $this->repairSummary($business, $periodKey, $expected, $summary);

        return [
            'business_id' => $business->id,
            'business_name' => $business->name,
            'period_key' => $periodKey,
            'status' => 'repaired',
            'discrepancies' => $discrepancies,
            'expected' => $expected['totals'],
            'actual' => $this->summarySnapshot($repaired),
            'repaired' => true,
        ];
    }

    /**
     * @return array{
     *     has_ledger_activity: bool,
     *     totals: array{
     *         total_eligible_units: int,
     *         included_units_consumed: int,
     *         extra_billable_units: int,
     *         estimated_extra_charges: string,
     *         unconfigured_skipped_units: int,
     *         period_starts_at: ?string,
     *         period_ends_at: ?string
     *     }
     * }
     */
    public function expectedTotalsFromLedger(Business $business, string $periodKey): array
    {
        $entries = AiUsageLedgerEntry::query()
            ->where('business_id', $business->id)
            ->where('period_key', $periodKey)
            ->orderBy('id')
            ->get();

        $reversedIds = $entries
            ->where('event_type', UsageLedgerEventType::Reversal)
            ->where('processing_outcome', UsageProcessingOutcome::Reversed)
            ->pluck('reverses_ledger_entry_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        $totalEligible = 0;
        $included = 0;
        $extra = 0;
        $charges = Money::zero();
        $unconfigured = 0;
        $periodStarts = null;
        $periodEnds = null;

        foreach ($entries as $entry) {
            $periodStarts ??= $entry->period_starts_at?->toIso8601String();
            $periodEnds ??= $entry->period_ends_at?->toIso8601String();

            if ($entry->processing_outcome === UsageProcessingOutcome::SkippedNoPlan
                || $entry->processing_outcome === UsageProcessingOutcome::SkippedInactivePlan
            ) {
                $unconfigured += max(0, (int) $entry->quantity);

                continue;
            }

            if ($entry->event_type !== UsageLedgerEventType::Usage
                || $entry->processing_outcome !== UsageProcessingOutcome::Recorded
            ) {
                continue;
            }

            if (in_array((int) $entry->id, $reversedIds, true)) {
                continue;
            }

            $totalEligible += (int) $entry->quantity;
            $included += (int) $entry->included_units_consumed;
            $extra += (int) $entry->extra_billable_units;
            $charges = Money::add($charges, (string) $entry->extra_charge_amount);
        }

        return [
            'has_ledger_activity' => $entries->isNotEmpty(),
            'totals' => [
                'total_eligible_units' => $totalEligible,
                'included_units_consumed' => $included,
                'extra_billable_units' => $extra,
                'estimated_extra_charges' => $charges,
                'unconfigured_skipped_units' => $unconfigured,
                'period_starts_at' => $periodStarts,
                'period_ends_at' => $periodEnds,
            ],
        ];
    }

    /**
     * @param  array{has_ledger_activity: bool, totals: array<string, mixed>}  $expected
     */
    private function repairSummary(
        Business $business,
        string $periodKey,
        array $expected,
        ?AiUsageBillingPeriodSummary $summary = null,
    ): AiUsageBillingPeriodSummary {
        return DB::transaction(function () use ($business, $periodKey, $expected, $summary) {
            $locked = AiUsageBillingPeriodSummary::query()
                ->where('business_id', $business->id)
                ->where('period_key', $periodKey)
                ->lockForUpdate()
                ->first();

            // Recompute inside the lock so concurrent repairs stay idempotent.
            $freshExpected = $this->expectedTotalsFromLedger($business, $periodKey);
            $totals = $freshExpected['totals'];
            $plan = $this->plans->currentActivePlan($business);

            $bounds = $this->periodBounds($business, $periodKey, $totals);

            if ($locked === null && $summary === null) {
                $locked = AiUsageBillingPeriodSummary::query()->create([
                    'business_id' => $business->id,
                    'period_key' => $periodKey,
                    'period_starts_at' => $bounds['starts'],
                    'period_ends_at' => $bounds['ends'],
                    'billing_plan_id' => $plan?->id,
                    'currency' => $plan?->currency,
                    'included_allowance' => $plan !== null ? (int) $plan->included_units : 0,
                    'total_eligible_units' => (int) $totals['total_eligible_units'],
                    'included_units_consumed' => (int) $totals['included_units_consumed'],
                    'extra_billable_units' => (int) $totals['extra_billable_units'],
                    'estimated_extra_charges' => Money::of($totals['estimated_extra_charges']),
                    'unconfigured_skipped_units' => (int) $totals['unconfigured_skipped_units'],
                ]);
            } else {
                $locked ??= $summary;
                $locked->period_starts_at = $bounds['starts'];
                $locked->period_ends_at = $bounds['ends'];
                $locked->billing_plan_id = $plan?->id ?? $locked->billing_plan_id;
                $locked->currency = $plan?->currency ?? $locked->currency;
                if ($plan !== null) {
                    $locked->included_allowance = (int) $plan->included_units;
                }
                $locked->total_eligible_units = (int) $totals['total_eligible_units'];
                $locked->included_units_consumed = (int) $totals['included_units_consumed'];
                $locked->extra_billable_units = (int) $totals['extra_billable_units'];
                $locked->estimated_extra_charges = Money::of($totals['estimated_extra_charges']);
                $locked->unconfigured_skipped_units = (int) $totals['unconfigured_skipped_units'];
                $locked->save();
            }

            Log::info('billing.usage.summary_repaired', [
                'business_id' => $business->id,
                'period_key' => $periodKey,
                'totals' => $totals,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * @return list<array{business: Business, period_key: string}>
     */
    private function resolveTargets(?Business $business, ?string $periodKey): array
    {
        $periodKey = $periodKey !== null ? trim($periodKey) : null;

        if ($business !== null && $periodKey !== null && $periodKey !== '') {
            return [['business' => $business, 'period_key' => $periodKey]];
        }

        if ($business !== null) {
            $keys = AiUsageLedgerEntry::query()
                ->where('business_id', $business->id)
                ->distinct()
                ->orderBy('period_key')
                ->pluck('period_key')
                ->merge(
                    AiUsageBillingPeriodSummary::query()
                        ->where('business_id', $business->id)
                        ->pluck('period_key')
                )
                ->unique()
                ->values();

            if ($keys->isEmpty()) {
                $keys = collect([$this->periods->resolve($business, now())['period_key']]);
            }

            return $keys->map(fn (string $key) => [
                'business' => $business,
                'period_key' => $key,
            ])->all();
        }

        if ($periodKey !== null && $periodKey !== '') {
            $businessIds = AiUsageLedgerEntry::query()
                ->where('period_key', $periodKey)
                ->distinct()
                ->pluck('business_id')
                ->merge(
                    AiUsageBillingPeriodSummary::query()
                        ->where('period_key', $periodKey)
                        ->pluck('business_id')
                )
                ->unique()
                ->values();

            /** @var Collection<int, Business> $businesses */
            $businesses = Business::query()->whereIn('id', $businessIds)->get()->keyBy('id');

            return $businessIds->map(function ($id) use ($businesses, $periodKey) {
                $biz = $businesses->get($id);
                if ($biz === null) {
                    throw new BillingException("Business {$id} not found for reconciliation.");
                }

                return ['business' => $biz, 'period_key' => $periodKey];
            })->all();
        }

        // Platform-wide: every summary row plus any ledger period without a summary.
        $pairs = AiUsageBillingPeriodSummary::query()
            ->get(['business_id', 'period_key'])
            ->map(fn ($row) => $row->business_id.':'.$row->period_key)
            ->merge(
                AiUsageLedgerEntry::query()
                    ->select('business_id', 'period_key')
                    ->distinct()
                    ->get()
                    ->map(fn ($row) => $row->business_id.':'.$row->period_key)
            )
            ->unique()
            ->values();

        $businessIds = $pairs->map(fn (string $pair) => (int) explode(':', $pair, 2)[0])->unique()->values();
        $businesses = Business::query()->whereIn('id', $businessIds)->get()->keyBy('id');

        return $pairs->map(function (string $pair) use ($businesses) {
            [$id, $key] = explode(':', $pair, 2);
            $biz = $businesses->get((int) $id);
            if ($biz === null) {
                throw new BillingException("Business {$id} not found for reconciliation.");
            }

            return ['business' => $biz, 'period_key' => $key];
        })->all();
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $actual
     * @return list<string>
     */
    private function diffTotals(array $expected, array $actual): array
    {
        $fields = [
            'total_eligible_units',
            'included_units_consumed',
            'extra_billable_units',
            'unconfigured_skipped_units',
        ];

        $discrepancies = [];
        foreach ($fields as $field) {
            if ((int) $expected[$field] !== (int) $actual[$field]) {
                $discrepancies[] = $field;
            }
        }

        $expectedCharge = BigDecimal::of((string) $expected['estimated_extra_charges'])
            ->toScale(Money::SCALE, RoundingMode::HalfUp);
        $actualCharge = BigDecimal::of((string) $actual['estimated_extra_charges'])
            ->toScale(Money::SCALE, RoundingMode::HalfUp);

        if (! $expectedCharge->isEqualTo($actualCharge)) {
            $discrepancies[] = 'estimated_extra_charges';
        }

        return $discrepancies;
    }

    /**
     * @return array<string, mixed>
     */
    private function summarySnapshot(AiUsageBillingPeriodSummary $summary): array
    {
        return [
            'total_eligible_units' => (int) $summary->total_eligible_units,
            'included_units_consumed' => (int) $summary->included_units_consumed,
            'extra_billable_units' => (int) $summary->extra_billable_units,
            'estimated_extra_charges' => (string) Money::of($summary->estimated_extra_charges),
            'unconfigured_skipped_units' => (int) $summary->unconfigured_skipped_units,
            'included_allowance' => (int) $summary->included_allowance,
            'currency' => $summary->currency,
        ];
    }

    /**
     * @param  array<string, mixed>  $totals
     * @return array{starts: \Carbon\CarbonImmutable, ends: \Carbon\CarbonImmutable}
     */
    private function periodBounds(Business $business, string $periodKey, array $totals): array
    {
        if (! empty($totals['period_starts_at']) && ! empty($totals['period_ends_at'])) {
            return [
                'starts' => \Carbon\CarbonImmutable::parse($totals['period_starts_at'])->utc(),
                'ends' => \Carbon\CarbonImmutable::parse($totals['period_ends_at'])->utc(),
            ];
        }

        [$year, $month] = array_map('intval', explode('-', $periodKey));
        $sample = \Carbon\CarbonImmutable::create($year, $month, 15, 12, 0, 0, $this->periods->timezoneFor($business));
        $resolved = $this->periods->resolve($business, $sample);

        return [
            'starts' => $resolved['period_starts_at'],
            'ends' => $resolved['period_ends_at'],
        ];
    }
}
