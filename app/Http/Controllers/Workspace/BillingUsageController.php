<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\BillingPeriodResolver;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Billing\Services\SubscriptionStatusService;
use App\Domain\Billing\Services\TenantCreditDashboardService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Services\WhatsAppMessageCostRecorder;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Tenant-facing AI usage + credit overview (estimates / ledger only).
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
        private readonly TenantCreditDashboardService $credits,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionEnquiryService $enquiries,
        private readonly SubscriptionStatusService $subscriptionStatus,
        private readonly WhatsAppMessageCostRecorder $whatsAppMessageCosts,
    ) {}

    public function index(Request $request): View
    {
        // Reuse active-membership convention used by Chatbot Control Center.
        $this->authorize(BusinessPermission::BillingManage->value);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $periodKey = $request->string('period_key')->toString();
        if ($periodKey === '') {
            $periodKey = $this->periods->resolve($business, now())['period_key'];
        }

        $creditOverview = $this->credits->overview($business);
        $billingOwner = $this->billingOwners->resolveForBusiness($business);
        $canManageBilling = $this->billingOwners->userOwns($request->user(), $billingOwner);

        return view('billing.usage', [
            'business' => $business,
            'overview' => $this->usage->tenantUsageOverview($business),
            'creditOverview' => $creditOverview,
            'canManageBilling' => $canManageBilling,
            'creditUsage' => $this->credits->paginateUsage($business),
            'ledger' => $this->usage->paginateLedgerForBusiness($business, $periodKey),
            'periodKey' => $periodKey,
            'refreshSeconds' => 30,
            'subscriptionEnquiries' => $this->enquiries->recentForBusiness($business),
            'subscriptionStatus' => $this->subscriptionStatus->forBusiness($business),
            'whatsAppMessageCosts' => $this->whatsAppMessageCosts->overviewForBusiness($business),
        ]);
    }
}
