<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignBillingPlanRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Super Admin assignment of billing plans to tenant businesses.
 */
class BillingAssignmentController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BillingPlanService $plans,
    ) {}

    public function create(): View
    {
        $this->authorize('assign', BillingPlan::class);

        return view('admin.billing.assignments.create', [
            'plans' => BillingPlan::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'businesses' => Business::query()
                ->orderBy('name')
                ->limit(500)
                ->get(['id', 'name', 'slug', 'is_active']),
        ]);
    }

    public function store(AssignBillingPlanRequest $request): RedirectResponse
    {
        $this->authorize('assign', BillingPlan::class);

        $business = Business::query()->findOrFail((int) $request->input('business_id'));
        $plan = BillingPlan::query()->findOrFail((int) $request->input('billing_plan_id'));

        try {
            $this->plans->assignPlanToBusiness(
                $business,
                $plan,
                $request->user(),
                $request->input('notes'),
            );
        } catch (BillingException $e) {
            return back()->withInput()->withErrors(['assignment' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.billing.usage.index', ['business_id' => $business->id])
            ->with('success', 'Plan assigned. Mid-period changes apply immediately to subsequent usage; history is preserved.');
    }
}
