<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\StoreOrderRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class OrderController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly OrderService $orders,
    ) {}

    public function index(): View
    {
        $this->authorize('viewAny', Order::class);

        $business = $this->businessContext->business();

        return view('orders.index', [
            'orders' => $this->orders->paginateForBusiness($business),
            'currency' => $business->currency,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Order::class);

        $business = $this->businessContext->business();

        return view('orders.create', [
            'variants' => $this->orders->sellableVariantsForBusiness($business),
            'customers' => $this->orders->activeCustomersForBusiness($business),
            'currency' => $business->currency,
        ]);
    }

    public function store(StoreOrderRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();
        $data = $request->validated();

        try {
            $order = $this->orders->createDraft($business, [
                'items' => $data['items'],
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'customer_phone' => $data['customer_phone'] ?? null,
                'delivery_address' => $data['delivery_address'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'user' => $request->user(),
            ]);
        } catch (OrderException $exception) {
            $errorKey = str_contains(strtolower($exception->getMessage()), 'customer')
                ? 'customer_id'
                : 'items';

            return back()
                ->withInput()
                ->withErrors([$errorKey => $exception->getMessage()]);
        }

        return redirect()
            ->route('orders.show', $order)
            ->with('success', 'Draft order created.');
    }

    public function show(Order $order): View
    {
        $this->authorize('view', $order);

        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $order->load(['items', 'createdByUser', 'customer', 'conversation']);

        return view('orders.show', [
            'order' => $order,
            'currency' => $order->currency ?: $business->currency,
        ]);
    }
}
