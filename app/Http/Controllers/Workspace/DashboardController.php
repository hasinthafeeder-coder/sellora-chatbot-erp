<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Analytics\Services\TenantWorkspaceDashboardService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Models\BusinessMembership;
use App\Domain\Workspace\Services\TenantOnboardingChecklistService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\AnalyticsDateRangeRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

class DashboardController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly TenantWorkspaceDashboardService $workspaceDashboard,
        private readonly TenantOnboardingChecklistService $onboardingChecklist,
    ) {}

    public function __invoke(AnalyticsDateRangeRequest $request): View|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $membershipCount = BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('business', fn ($query) => $query->where('is_active', true))
            ->count();

        if ($membershipCount > 0) {
            $this->ensureBusinessContext($user, $request);
        }

        $dashboard = null;
        $onboarding = null;
        $filters = $request->dateInput();
        $business = $this->businessContext->business();

        if ($membershipCount > 0 && $business !== null) {
            try {
                $dashboard = $this->workspaceDashboard->forBusiness($business, $filters);
                $onboarding = $this->onboardingChecklist->forBusiness($business);
            } catch (InvalidArgumentException $e) {
                return redirect()
                    ->route('dashboard')
                    ->withErrors(['preset' => $e->getMessage()]);
            }
        }

        return view('dashboard.index', [
            'hasBusinessMembership' => $membershipCount > 0,
            'dashboard' => $dashboard,
            'onboarding' => $onboarding,
            'filters' => $filters,
        ]);
    }

    /**
     * If the session has no verified business yet, activate the user's first
     * active membership. Client-supplied IDs are never trusted here.
     */
    private function ensureBusinessContext(User $user, AnalyticsDateRangeRequest $request): void
    {
        $sessionId = $request->session()->get(BusinessContext::SESSION_KEY);

        if ($sessionId !== null && $sessionId !== '') {
            try {
                $this->businessContext->activate($user, $sessionId, $request);

                return;
            } catch (\Throwable) {
                $request->session()->forget(BusinessContext::SESSION_KEY);
            }
        }

        $membership = BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('business', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->first();

        if ($membership === null) {
            return;
        }

        $this->businessContext->activate($user, $membership->business_id, $request);
    }
}
