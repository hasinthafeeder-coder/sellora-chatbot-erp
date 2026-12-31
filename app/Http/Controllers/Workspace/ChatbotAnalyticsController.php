<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Analytics\Services\TenantChatbotAnalyticsService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Analytics\AnalyticsDateRangeRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Tenant Chatbot Operations & Analytics dashboard.
 *
 * Scoped exclusively through BusinessContext — client business IDs are ignored.
 */
class ChatbotAnalyticsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly TenantChatbotAnalyticsService $analytics,
    ) {}

    public function __invoke(AnalyticsDateRangeRequest $request): View
    {
        $this->authorize(BusinessPermission::ReportsView->value);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        try {
            $dashboard = $this->analytics->dashboardForBusiness($business, $request->dateInput());
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('chatbot.analytics')
                ->withErrors(['preset' => $e->getMessage()]);
        }

        return view('chatbot.analytics', [
            'business' => $business,
            'dashboard' => $dashboard,
            'filters' => $request->dateInput(),
        ]);
    }
}
