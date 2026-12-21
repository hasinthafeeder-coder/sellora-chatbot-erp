<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Models\AiProviderUsageAttempt;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Services\BillingProfitabilityService;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Platform-admin AI credit usage, cost, and profitability reporting.
 */
class BillingProfitabilityController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BillingProfitabilityService $profitability,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly CreditAccountService $credits,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewUsage', BillingPlan::class);

        $from = $this->parseDate($request->string('from')->toString(), true);
        $to = $this->parseDate($request->string('to')->toString(), false);
        $businessId = $request->integer('business_id') ?: null;

        $summary = $this->profitability->platformSummary($from, $to);

        $businesses = Business::query()->orderBy('name')->limit(500)->get(['id', 'name']);
        $rows = Business::query()
            ->when($businessId !== null, fn ($q) => $q->whereKey($businessId))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $table = $rows->getCollection()->map(
            fn (Business $business) => $this->profitability->businessRow($business, $from, $to)
        );

        return view('admin.billing.profitability.index', [
            'summary' => $summary,
            'businesses' => $businesses,
            'selectedBusinessId' => $businessId,
            'from' => $from->timezone('Asia/Colombo')->toDateString(),
            'to' => $to->timezone('Asia/Colombo')->toDateString(),
            'rows' => $table,
            'paginator' => $rows,
            'refreshSeconds' => 30,
        ]);
    }

    public function show(Request $request, Business $business): View
    {
        $this->authorize('viewUsage', BillingPlan::class);

        $from = $this->parseDate($request->string('from')->toString(), true);
        $to = $this->parseDate($request->string('to')->toString(), false);

        $row = $this->profitability->businessRow($business, $from, $to);
        $eligibility = $this->subscriptions->evaluateEligibility($business);
        $balance = $this->credits->balance($business, $eligibility['eligible']);

        $attempts = AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->whereBetween('occurred_at', [$from, $to])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.billing.profitability.show', [
            'business' => $business,
            'row' => $row,
            'balance' => $balance,
            'eligibility' => $eligibility,
            'attempts' => $attempts,
            'from' => $from->timezone('Asia/Colombo')->toDateString(),
            'to' => $to->timezone('Asia/Colombo')->toDateString(),
        ]);
    }

    private function parseDate(string $value, bool $start): CarbonImmutable
    {
        if ($value === '') {
            $now = CarbonImmutable::now('Asia/Colombo');

            return $start ? $now->startOfMonth()->utc() : $now->endOfDay()->utc();
        }

        $parsed = CarbonImmutable::createFromFormat('Y-m-d', $value, 'Asia/Colombo');
        if ($parsed === false) {
            $now = CarbonImmutable::now('Asia/Colombo');

            return $start ? $now->startOfMonth()->utc() : $now->endOfDay()->utc();
        }

        return $start ? $parsed->startOfDay()->utc() : $parsed->endOfDay()->utc();
    }
}
