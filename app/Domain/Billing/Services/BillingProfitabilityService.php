<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Enums\ProviderCostStatus;
use App\Domain\Billing\Models\AiProviderUsageAttempt;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Administrator profitability estimates from recorded billing data.
 *
 * Does not invent hosting, messaging, or payment-fee costs when not integrated.
 * Promotional welcome credits are never recognized as cash revenue.
 * Prepaid credit sales are recognized once at verified allocation (not again on spend).
 */
class BillingProfitabilityService
{
    /**
     * @return array<string, mixed>
     */
    public function platformSummary(?DateTimeInterface $from = null, ?DateTimeInterface $to = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);

        $subscriptionRevenue = $this->recognizedSubscriptionRevenue($from, $to);
        $prepaidRevenue = $this->verifiedPrepaidCreditRevenue($from, $to);
        $welcomeIssued = $this->promotionalCreditsIssued($from, $to);

        $usage = $this->usageAggregates(null, $from, $to);
        $recognizedRevenue = Money::add($subscriptionRevenue, $prepaidRevenue);
        $directCosts = $usage['estimated_provider_cost_lkr'];

        $gross = Money::subtract($recognizedRevenue, $directCosts);
        $includedExpenses = [
            'estimated_ai_provider_cost_lkr' => [
                'amount' => $directCosts,
                'status' => 'estimated',
                'included' => true,
            ],
            'reconciled_ai_provider_cost_lkr' => [
                'amount' => $usage['reconciled_provider_cost_lkr'],
                'status' => 'reconciled_when_available',
                'included' => false,
            ],
            'messaging_provider_costs' => ['amount' => null, 'status' => 'unavailable', 'included' => false],
            'hosting_infrastructure' => ['amount' => null, 'status' => 'unavailable', 'included' => false],
            'media_storage_processing' => ['amount' => null, 'status' => 'unavailable', 'included' => false],
            'payment_gateway_fees' => ['amount' => null, 'status' => 'unavailable', 'included' => false],
        ];

        $netBasisCosts = $directCosts; // only included recorded expenses
        $net = Money::subtract($recognizedRevenue, $netBasisCosts);

        return [
            'period' => [
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
                'timezone' => 'Asia/Colombo',
                'currency' => 'LKR',
            ],
            'active_paid_subscriptions' => $this->activePaidSubscriptionCount($to),
            'recognized_subscription_revenue' => [
                'amount' => $subscriptionRevenue,
                'basis' => 'Sum of subscription period price_amount for periods activated in range (admin-recorded verified periods). Estimate — accounting policy open.',
                'status' => 'estimated',
            ],
            'verified_prepaid_credit_purchase_revenue' => [
                'amount' => $prepaidRevenue,
                'basis' => 'Sum of purchased credit original_amount allocated in range with purchase_reference. Not re-recognized on consumption.',
                'status' => 'estimated',
            ],
            'promotional_welcome_credits_issued' => [
                'amount' => $welcomeIssued,
                'basis' => 'Non-revenue promotional metric only.',
                'status' => 'recorded',
                'is_revenue' => false,
            ],
            'ai_request_count' => $usage['ai_request_count'],
            'usage_by_modality' => $usage['by_modality'],
            'usage_by_provider_model' => $usage['by_provider_model'],
            'estimated_provider_cost' => [
                'amount' => $usage['estimated_provider_cost_lkr'],
                'status' => 'estimated',
                'incomplete_count' => $usage['incomplete_cost_count'],
            ],
            'reconciled_provider_cost' => [
                'amount' => $usage['reconciled_provider_cost_lkr'],
                'status' => 'reconciled',
            ],
            'customer_credit_debits' => [
                'amount' => $usage['customer_credit_debits'],
                'status' => 'recorded',
                'note' => 'Customer credit consumption is not additional revenue.',
            ],
            'estimated_gross_contribution' => [
                'amount' => $gross,
                'formula' => 'recognized_revenue − classified_direct_service_delivery_costs',
                'direct_costs_included' => ['estimated_ai_provider_cost_lkr'],
                'status' => 'estimated_incomplete_if_other_direct_costs_missing',
            ],
            'estimated_net_profit' => [
                'amount' => $net,
                'formula' => 'recognized_revenue − all_included_recorded_expenses',
                'expenses' => $includedExpenses,
                'status' => 'incomplete',
                'note' => 'Net profit is incomplete because messaging, hosting, media, and payment-fee categories are unavailable.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function businessRow(Business $business, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);
        $eligibility = app(SubscriptionBillingService::class)->evaluateEligibility($business, $to);
        $balance = app(CreditAccountService::class)->balance($business, $eligibility['eligible'], $to);
        $usage = $this->usageAggregates((int) $business->id, $from, $to);

        $subscriptionRevenue = $this->recognizedSubscriptionRevenue($from, $to, (int) $business->id);
        $prepaidRevenue = $this->verifiedPrepaidCreditRevenue($from, $to, (int) $business->id);
        $welcomeIssued = $this->promotionalCreditsIssued($from, $to, (int) $business->id);
        $recognized = Money::add($subscriptionRevenue, $prepaidRevenue);
        $gross = Money::subtract($recognized, $usage['estimated_provider_cost_lkr']);
        $netIncomplete = true;

        $latest = AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        return [
            'business_id' => (int) $business->id,
            'business_name' => $business->name,
            'subscription_status' => $eligibility['code'],
            'subscription_eligible' => $eligibility['eligible'],
            'available_credits' => $balance['total_available'],
            'reserved_credits' => $balance['reserved'],
            'spendable_credits' => $balance['spendable'],
            'welcome_credits_issued' => $welcomeIssued,
            'purchased_credits_allocated' => $prepaidRevenue,
            'ai_requests_by_modality' => $usage['by_modality'],
            'customer_credit_debits' => $usage['customer_credit_debits'],
            'estimated_provider_cost' => $usage['estimated_provider_cost_lkr'],
            'reconciled_provider_cost' => $usage['reconciled_provider_cost_lkr'],
            'estimated_gross_contribution' => $gross,
            'estimated_net_profit' => null,
            'net_profit_status' => $netIncomplete ? 'incomplete' : 'estimated',
            'incomplete_cost_count' => $usage['incomplete_cost_count'],
            'latest_usage_at' => $latest?->occurred_at?->toIso8601String(),
            'period' => [
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
                'currency' => 'LKR',
            ],
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function normalizePeriod(?DateTimeInterface $from, ?DateTimeInterface $to): array
    {
        $to = CarbonImmutable::instance($to ?? now())->timezone('Asia/Colombo')->endOfDay()->utc();
        $from = CarbonImmutable::instance($from ?? $to->timezone('Asia/Colombo')->startOfMonth())
            ->timezone('Asia/Colombo')
            ->startOfDay()
            ->utc();

        return [$from, $to];
    }

    private function recognizedSubscriptionRevenue(
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?int $businessId = null,
    ): string {
        $query = BillingSubscription::query()
            ->whereBetween('current_period_starts_at', [$from, $to])
            ->whereIn('status', [
                BillingSubscriptionStatus::Active->value,
                BillingSubscriptionStatus::Cancelled->value,
                BillingSubscriptionStatus::Expired->value,
            ]);

        if ($businessId !== null) {
            $query->where('business_id', $businessId);
        }

        $sum = $query->sum('price_amount');

        return Money::of($sum === null || $sum === '' ? '0' : (string) $sum, 'Subscription revenue');
    }

    private function verifiedPrepaidCreditRevenue(
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?int $businessId = null,
    ): string {
        $query = BillingCreditAllocation::query()
            ->where('source', CreditAllocationSource::Purchased->value)
            ->whereNotNull('purchase_reference')
            ->whereBetween('allocated_at', [$from, $to]);

        if ($businessId !== null) {
            $query->where('business_id', $businessId);
        }

        $sum = $query->sum('original_amount');

        return Money::of($sum === null || $sum === '' ? '0' : (string) $sum, 'Prepaid revenue');
    }

    private function promotionalCreditsIssued(
        CarbonImmutable $from,
        CarbonImmutable $to,
        ?int $businessId = null,
    ): string {
        $query = BillingCreditAllocation::query()
            ->where('source', CreditAllocationSource::Welcome->value)
            ->whereBetween('allocated_at', [$from, $to]);

        if ($businessId !== null) {
            $query->where('business_id', $businessId);
        }

        $sum = $query->sum('original_amount');

        return Money::of($sum === null || $sum === '' ? '0' : (string) $sum, 'Welcome credits');
    }

    private function activePaidSubscriptionCount(CarbonImmutable $at): int
    {
        return BillingSubscription::query()
            ->where('status', BillingSubscriptionStatus::Active->value)
            ->where('current_period_starts_at', '<=', $at)
            ->where('current_period_ends_at', '>', $at)
            ->distinct('business_id')
            ->count('business_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function usageAggregates(?int $businessId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $base = AiProviderUsageAttempt::query()
            ->whereBetween('occurred_at', [$from, $to])
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId));

        $aiRequestCount = (clone $base)->count();
        $customerDebits = (clone $base)->sum('customer_credit_debit_lkr');
        $estimated = (clone $base)->sum('estimated_provider_cost_lkr');
        $reconciled = (clone $base)->sum('reconciled_provider_cost_lkr');
        $incomplete = (clone $base)->where('provider_cost_status', ProviderCostStatus::Incomplete->value)->count();

        $byModality = (clone $base)
            ->select('modality', DB::raw('count(*) as c'))
            ->groupBy('modality')
            ->pluck('c', 'modality')
            ->all();

        $byProviderModel = (clone $base)
            ->select('provider', 'model', DB::raw('count(*) as c'))
            ->groupBy('provider', 'model')
            ->get()
            ->map(fn ($row) => [
                'provider' => $row->provider,
                'model' => $row->model,
                'count' => (int) $row->c,
            ])
            ->all();

        return [
            'ai_request_count' => $aiRequestCount,
            'customer_credit_debits' => Money::of(
                $customerDebits === null || $customerDebits === '' ? '0' : (string) $customerDebits,
                'Customer debits'
            ),
            'estimated_provider_cost_lkr' => Money::of(
                $estimated === null || $estimated === '' ? '0' : (string) $estimated,
                'Estimated provider cost'
            ),
            'reconciled_provider_cost_lkr' => Money::of(
                $reconciled === null || $reconciled === '' ? '0' : (string) $reconciled,
                'Reconciled provider cost'
            ),
            'incomplete_cost_count' => $incomplete,
            'by_modality' => $byModality,
            'by_provider_model' => $byProviderModel,
        ];
    }
}
