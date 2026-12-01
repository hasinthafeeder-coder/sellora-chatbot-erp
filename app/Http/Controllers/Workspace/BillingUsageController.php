<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPeriodResolver;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Tenant-facing AI usage overview (estimates only).
 *
 * Scoped exclusively via authenticated BusinessContext.
 */
class BillingUsageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly AiUsageBillingService $usage,
        private readonly BillingPeriodResolver $periods,
    ) {}

    public function index(Request $request): View
    {
        // Reuse active-membership convention used by Chatbot Control Center.
        $this->authorize('viewAny', ChatbotSetting::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $periodKey = $request->string('period_key')->toString();
        if ($periodKey === '') {
            $periodKey = $this->periods->resolve($business, now())['period_key'];
        }

        return view('billing.usage', [
            'business' => $business,
            'overview' => $this->usage->tenantUsageOverview($business),
            'ledger' => $this->usage->paginateLedgerForBusiness($business, $periodKey),
            'periodKey' => $periodKey,
        ]);
    }
}
