<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Analytics\Services\PlatformChatbotAnalyticsService;
use App\Domain\Billing\Models\BillingPlan;
use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\AnalyticsDateRangeRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Super Admin platform-wide chatbot operations analytics.
 *
 * Authorization: platform.admin middleware + BillingPlan::viewUsage gate
 * (existing platform-admin capability — no BusinessContext).
 */
class PlatformAnalyticsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly PlatformChatbotAnalyticsService $analytics,
    ) {}

    public function __invoke(AnalyticsDateRangeRequest $request): View
    {
        $this->authorize('viewUsage', BillingPlan::class);

        try {
            $dashboard = $this->analytics->dashboard(
                $request->dateInput(),
                (int) ($request->input('per_page') ?: 20),
            );
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('admin.analytics.index')
                ->withErrors(['preset' => $e->getMessage()]);
        }

        return view('admin.analytics.index', [
            'dashboard' => $dashboard,
            'filters' => $request->dateInput(),
        ]);
    }
}
