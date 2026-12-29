<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\AiProviderUsageAttempt;
use App\Domain\Billing\Models\BillingLowCreditNotification;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class TenantCreditDashboardService
{
    public function __construct(
        private readonly CreditAccountService $credits,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly AiUsageBillingService $hybridUsage,
        private readonly StripeCatalogService $stripeCatalog,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionPlanCatalog $plans,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Business $business): array
    {
        $eligibility = $this->subscriptions->evaluateEligibility($business);
        $balance = $this->credits->balance($business, $eligibility['eligible']);
        $billingOwner = $this->billingOwners->resolveForBusiness($business);
        $ownerBusinesses = $this->billingOwners->businessesForOwner($billingOwner);

        $tz = $business->timezone ?: 'Asia/Colombo';
        $now = CarbonImmutable::now($tz);
        $todayStart = $now->startOfDay()->utc();
        $monthStart = $now->startOfMonth()->utc();

        $todayDebit = $this->sumDebits($business, $todayStart);
        $monthDebit = $this->sumDebits($business, $monthStart);
        $todayCount = $this->countAttempts($business, $todayStart);
        $monthCount = $this->countAttempts($business, $monthStart);
        $byModality = AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->where('occurred_at', '>=', $monthStart)
            ->selectRaw('modality, count(*) as c')
            ->groupBy('modality')
            ->pluck('c', 'modality')
            ->all();

        $latest = AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->orderByDesc('occurred_at')
            ->first();

        $lowCredit = BillingLowCreditNotification::query()
            ->where(function ($q) use ($business, $billingOwner): void {
                $q->where('billing_owner_id', $billingOwner->id)
                    ->orWhere(function ($legacy) use ($business): void {
                        $legacy->whereNull('billing_owner_id')
                            ->where('business_id', $business->id);
                    });
            })
            ->orderByDesc('notified_at')
            ->first();

        $exhausted = $eligibility['eligible']
            && Money::compare($balance['spendable'], Money::zero()) <= 0
            && Money::compare($balance['total_available'], Money::zero()) <= 0;

        $topUpAvailable = $this->stripeCatalog->creditTopUpAvailable();
        $subscriptionCheckout = $this->plans->gatewayCheckoutAvailable();
        $plan = $this->stripeCatalog->subscriptionPlan();

        return [
            'currency' => 'LKR',
            'balance' => $balance,
            'subscription' => [
                'eligible' => $eligibility['eligible'],
                'code' => $eligibility['code'],
                'reason' => $eligibility['reason'],
                'access_through' => $eligibility['access_through'],
                'checkout_available' => $subscriptionCheckout,
                'enquiry_available' => $this->plans->enquiryModeEnabled(),
                'payhere_available' => $this->plans->payHereRecurringAvailable(),
                'plan' => $plan,
            ],
            'usage' => [
                'today_credit_debit' => $todayDebit,
                'month_credit_debit' => $monthDebit,
                'today_request_count' => $todayCount,
                'month_request_count' => $monthCount,
                'by_modality' => $byModality,
                'latest_at' => $latest?->occurred_at?->timezone($tz)->toIso8601String(),
            ],
            'states' => [
                'low_credit_warning' => $lowCredit !== null
                    && $lowCredit->notified_at !== null
                    && $lowCredit->notified_at->greaterThan($now->subDays(30)->utc()),
                'exhausted' => $exhausted || (! $eligibility['eligible'] && ($eligibility['code'] === 'insufficient_credits' || Money::compare($balance['spendable'], Money::zero()) <= 0)),
                'ai_paused' => ! $eligibility['eligible'] || $exhausted,
                'pause_reason' => ! $eligibility['eligible']
                    ? $eligibility['reason']
                    : ($exhausted ? 'Insufficient spendable AI credits.' : null),
            ],
            'top_up' => [
                'available' => $topUpAvailable,
                'status' => $topUpAvailable ? 'configured' : 'not_configured',
                'message' => $topUpAvailable
                    ? null
                    : 'Payment top-up is not configured for this deployment. Contact '.config('brand.operator_name', 'FeederGlobal').' to add credits after verified payment, or configure Stripe credit packs.',
            ],
            'labels' => [
                'provider_cost_note' => 'Provider cost is '.config('brand.operator_name', 'FeederGlobal').'’s measured AI cost. Your credit debit uses the approved conversion when pricing is configured.',
                'estimate_note' => 'Balances come from the server-side credit ledger shared across your billing owner account. Browser values are not financial truth.',
                'shared_pool_note' => 'AI credits and subscription eligibility are shared across all businesses under your billing owner account.',
            ],
            'shared_pool' => [
                'billing_owner_id' => (int) $billingOwner->id,
                'business_count' => $ownerBusinesses->count(),
                'business_names' => $ownerBusinesses->pluck('name')->all(),
            ],
            'per_business_usage' => $this->perBusinessUsageBreakdown($ownerBusinesses, $monthStart),
            'hybrid_plan_overview' => $this->hybridUsage->tenantUsageOverview($business),
        ];
    }

    /**
     * @return LengthAwarePaginator<int, AiProviderUsageAttempt>
     */
    public function paginateUsage(Business $business, int $perPage = 25): LengthAwarePaginator
    {
        return AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->with('platformConnection:id,display_name,platform,external_account_id')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  Collection<int, Business>  $businesses
     * @return list<array{business_id: int, business_name: string, month_credit_debit: string, month_request_count: int}>
     */
    private function perBusinessUsageBreakdown($businesses, CarbonImmutable $monthStart): array
    {
        $rows = [];
        foreach ($businesses as $memberBusiness) {
            $rows[] = [
                'business_id' => (int) $memberBusiness->id,
                'business_name' => $memberBusiness->name,
                'month_credit_debit' => $this->sumDebits($memberBusiness, $monthStart),
                'month_request_count' => $this->countAttempts($memberBusiness, $monthStart),
            ];
        }

        return $rows;
    }

    private function sumDebits(Business $business, CarbonImmutable $from): string
    {
        $sum = AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->where('occurred_at', '>=', $from)
            ->sum('customer_credit_debit_lkr');

        return Money::of($sum === null || $sum === '' ? '0' : (string) $sum, 'Credit debit');
    }

    private function countAttempts(Business $business, CarbonImmutable $from): int
    {
        return AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->where('occurred_at', '>=', $from)
            ->count();
    }
}
