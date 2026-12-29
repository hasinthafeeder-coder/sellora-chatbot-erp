<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Services\OrderQuantityResolutionService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\ResolveUnissuedQuantityRequest;
use Illuminate\Http\RedirectResponse;

class OrderQuantityResolutionController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly OrderService $orders,
        private readonly OrderQuantityResolutionService $resolutions,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function store(ResolveUnissuedQuantityRequest $request, Order $order): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();

        try {
            $resolution = $this->resolutions->resolve($business, $order, $request->user(), [
                'lines' => $data['lines'],
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => ($data['idempotency_key'] ?? null) !== null ? 'staff:'.$data['idempotency_key'] : null,
            ]);
        } catch (DeliveryOutcomeException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withInput($request->only(['reason', 'notes']))
                ->withErrors(['quantity_resolution' => $exception->getMessage()]);
        }

        $this->securityAudit->record(
            'order.quantity_resolved',
            $request->user(),
            $business,
            [
                'order_id' => $order->id,
                'order_quantity_resolution_id' => $resolution->id,
                'quantity' => (int) $resolution->lines->sum('quantity'),
            ],
        );

        return redirect()
            ->route('orders.show', $order)
            ->with('success', 'Unissued quantity resolved for delivery. Order total, amount due, payment and stock were not changed.');
    }
}
