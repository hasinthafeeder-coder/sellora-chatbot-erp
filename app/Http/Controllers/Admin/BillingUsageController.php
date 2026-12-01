<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Models\AiUsageBillingPeriodSummary;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPeriodResolver;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Super Admin tenant usage inspection (estimates / ledger / reconciliation).
 */
class BillingUsageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly AiUsageBillingService $usage,
        private readonly BillingPlanService $plans,
        private readonly BillingPeriodResolver $periods,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewUsage', BillingPlan::class);

        $businessId = $request->integer('business_id') ?: null;
        $periodKey = $request->string('period_key')->toString();
        $business = $businessId !== null
            ? Business::query()->find($businessId)
            : null;

        if ($periodKey === '' && $business !== null) {
            $periodKey = $this->periods->resolve($business, now())['period_key'];
        }

        $summaries = AiUsageBillingPeriodSummary::query()
            ->with(['business', 'plan'])
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->when($periodKey !== '', fn ($q) => $q->where('period_key', $periodKey))
            ->orderByDesc('period_starts_at')
            ->orderBy('business_id')
            ->paginate(25)
            ->withQueryString();

        $ledger = $this->usage->paginateLedgerForAdmin($businessId, $periodKey !== '' ? $periodKey : null);

        $overview = $business !== null
            ? $this->usage->tenantUsageOverview($business)
            : null;

        return view('admin.billing.usage.index', [
            'businesses' => Business::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'selectedBusinessId' => $businessId,
            'periodKey' => $periodKey,
            'summaries' => $summaries,
            'ledger' => $ledger,
            'overview' => $overview,
            'assignment' => $business !== null ? $this->plans->currentAssignment($business) : null,
        ]);
    }
}
