<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Services\OrderReturnReceiptService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\RecordReturnReceiptRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

class OrderReturnReceiptController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly OrderService $orders,
        private readonly OrderReturnReceiptService $receipts,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function store(RecordReturnReceiptRequest $request, Order $order, int $outcome): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();
        $timezone = $business->timezone ?: config('app.timezone', 'Asia/Colombo');

        $occurredAt = ($data['occurred_at'] ?? null) !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['occurred_at'], $timezone)->setTimezone(config('app.timezone'))
            : CarbonImmutable::now();

        try {
            $receipt = $this->receipts->receive($business, $order, $request->user(), $outcome, [
                'lines' => $data['lines'],
                'occurred_at' => $occurredAt,
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => ($data['idempotency_key'] ?? null) !== null ? 'staff:'.$data['idempotency_key'] : null,
            ]);
        } catch (DeliveryOutcomeException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withInput($request->only(['reason', 'notes', 'occurred_at']))
                ->withErrors(['return_receipt' => $exception->getMessage()]);
        }

        $this->securityAudit->record(
            'order.return_received',
            $request->user(),
            $business,
            [
                'order_id' => $order->id,
                'order_return_receipt_id' => $receipt->id,
                'order_delivery_outcome_id' => $outcome,
                'received_quantity' => (int) $receipt->lines->sum('received_quantity'),
                'sellable_quantity' => (int) $receipt->lines->sum('sellable_quantity'),
            ],
        );

        $sellable = (int) $receipt->lines->sum('sellable_quantity');
        $received = (int) $receipt->lines->sum('received_quantity');
        $message = $sellable > 0
            ? "Return receipt recorded. {$sellable} of {$received} received unit(s) were approved as sellable and returned to stock."
            : 'Return receipt recorded. No units were approved as sellable, so stock was not restored.';

        return redirect()
            ->route('orders.show', $order)
            ->with('success', $message);
    }
}
