<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\CompletedSalesService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\SalesIndexRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Task 32 Phase E — read-only Sales view (completed/fulfilled sales).
 *
 * Orders remains the lifecycle workspace; this controller never writes.
 */
class SalesController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly CompletedSalesService $sales,
    ) {}

    public function index(SalesIndexRequest $request): View
    {
        $this->authorize('viewAny', Order::class);

        $business = $this->businessContext->business();
        $filters = $request->filters();

        return view('sales.index', [
            'sales' => $this->sales->paginateForBusiness($business, 20, $filters),
            'currency' => $business->currency ?: 'LKR',
            'timezone' => $business->timezone ?: config('app.timezone'),
            'filters' => $filters,
        ]);
    }

    /**
     * A sale is an order; detail lives on the Orders workspace (single source of truth).
     * Non-completed or foreign orders are not exposed here.
     */
    public function show(Order $order): RedirectResponse
    {
        $this->authorize('view', $order);

        $business = $this->businessContext->business();

        abort_unless(
            $this->sales->queryForBusiness($business)->whereKey($order->id)->exists(),
            404,
        );

        return redirect()->route('orders.show', $order);
    }
}
