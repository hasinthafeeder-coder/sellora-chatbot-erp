<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Models\DeliveryFeeRule;
use App\Domain\Orders\Services\DeliveryFeeRuleService;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class DeliveryFeeRuleController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly DeliveryFeeRuleService $rules,
    ) {}

    public function index(): View
    {
        $this->authorize(BusinessPermission::OperationsManage->value);

        $business = $this->businessContext->business();

        return view('delivery-fees.index', [
            'rules' => $this->rules->listForBusiness($business),
            'currency' => $business->currency ?: 'LKR',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::OperationsManage->value);

        $validated = $request->validate([
            'match_type' => ['required', 'in:islandwide,district,city,postal'],
            'match_value' => ['nullable', 'string', 'max:191'],
            'fee_amount' => ['required', 'numeric', 'min:0'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        try {
            $this->rules->create($this->businessContext->business(), $validated);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['fee_amount' => $exception->getMessage()]);
        }

        return redirect()
            ->route('delivery-fees.index')
            ->with('success', 'Delivery fee rule added.');
    }

    public function deactivate(DeliveryFeeRule $deliveryFeeRule): RedirectResponse
    {
        $this->authorize(BusinessPermission::OperationsManage->value);

        try {
            $this->rules->deactivate($this->businessContext->business(), $deliveryFeeRule);
        } catch (InvalidArgumentException $exception) {
            abort(404);
        }

        return redirect()
            ->route('delivery-fees.index')
            ->with('success', 'Delivery fee rule deactivated.');
    }
}
