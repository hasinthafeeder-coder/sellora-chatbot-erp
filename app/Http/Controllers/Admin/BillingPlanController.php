<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Services\BillingPlanService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreBillingPlanRequest;
use App\Http\Requests\Admin\UpdateBillingPlanRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Super Admin billing plan management (no tenant BusinessContext).
 */
class BillingPlanController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BillingPlanService $plans,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', BillingPlan::class);

        $search = $request->string('q')->toString();

        return view('admin.billing.plans.index', [
            'plans' => $this->plans->paginatePlans($search !== '' ? $search : null),
            'search' => $search,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', BillingPlan::class);

        return view('admin.billing.plans.create', [
            'billingUnits' => BillingUnit::cases(),
            'periodKinds' => BillingPeriodKind::cases(),
        ]);
    }

    public function store(StoreBillingPlanRequest $request): RedirectResponse
    {
        $this->authorize('create', BillingPlan::class);

        try {
            $plan = $this->plans->createPlan($request->planPayload());
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['plan' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.billing.plans.edit', $plan)
            ->with('success', 'Billing plan created. No commercial defaults were invented beyond the values you entered.');
    }

    public function edit(BillingPlan $plan): View
    {
        $this->authorize('update', $plan);

        return view('admin.billing.plans.edit', [
            'plan' => $plan,
            'billingUnits' => BillingUnit::cases(),
            'periodKinds' => BillingPeriodKind::cases(),
        ]);
    }

    public function update(UpdateBillingPlanRequest $request, BillingPlan $plan): RedirectResponse
    {
        $this->authorize('update', $plan);

        try {
            $this->plans->updatePlan($plan, $request->planPayload());
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['plan' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.billing.plans.edit', $plan)
            ->with('success', 'Billing plan updated. Historical ledger snapshots are not rewritten.');
    }

    public function activate(BillingPlan $plan): RedirectResponse
    {
        $this->authorize('update', $plan);
        $this->plans->activate($plan);

        return redirect()
            ->route('admin.billing.plans.index')
            ->with('success', 'Billing plan activated.');
    }

    public function deactivate(BillingPlan $plan): RedirectResponse
    {
        $this->authorize('update', $plan);
        $this->plans->deactivate($plan);

        return redirect()
            ->route('admin.billing.plans.index')
            ->with('success', 'Billing plan deactivated.');
    }
}
