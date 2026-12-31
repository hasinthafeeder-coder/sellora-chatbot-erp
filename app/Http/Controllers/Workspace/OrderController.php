<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Fulfilment\Exceptions\FulfilmentException;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Exceptions\OrderInsufficientStockException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\FulfilOrderRequest;
use App\Http\Requests\Orders\StoreOrderRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OrderController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly OrderService $orders,
        private readonly FulfilmentService $fulfilment,
        private readonly OrderPaymentService $payments,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Order::class);

        $business = $this->businessContext->business();

        $filters = [
            'status' => OrderStatus::tryFrom((string) $request->query('status'))?->value,
            'payment_status' => OrderPaymentState::tryFrom((string) $request->query('payment_status'))?->value,
        ];

        return view('orders.index', [
            'orders' => $this->orders->paginateForBusiness($business, 20, $filters),
            'currency' => $business->currency,
            'filters' => $filters,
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
                'delivery_fee_amount' => $data['delivery_fee_amount'] ?? null,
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

        $order->load([
            'items',
            'createdByUser',
            'confirmedByUser',
            'customer',
            'conversation',
            'fulfilmentBatches' => fn ($query) => $query->orderByDesc('id'),
            'fulfilmentBatches.lines.orderItem',
            'fulfilmentBatches.createdByUser',
            'payments' => fn ($query) => $query->orderByDesc('id'),
            'payments.recordedByUser',
            'payments.decidedByUser',
            'deliveryOutcomes' => fn ($query) => $query->orderByDesc('id'),
            'deliveryOutcomes.lines.orderItem',
            'deliveryOutcomes.recordedByUser',
            'quantityResolutions' => fn ($query) => $query->orderByDesc('id'),
            'quantityResolutions.lines.orderItem',
            'quantityResolutions.resolvedByUser',
            'returnReceipts' => fn ($query) => $query->orderByDesc('id'),
            'returnReceipts.lines.orderItem',
            'returnReceipts.recordedByUser',
        ]);

        $user = request()->user();
        $isConfirmed = $order->status === OrderStatus::Confirmed;

        return view('orders.show', [
            'order' => $order,
            'currency' => $order->currency ?: $business->currency,
            'canConfirm' => $user?->can('confirm', $order) ?? false,
            'canFulfil' => $user?->can('fulfil', $order) ?? false,
            'canRecordDelivery' => $isConfirmed && ($user?->can('recordDelivery', $order) ?? false),
            'canCorrectDelivery' => $isConfirmed && ($user?->can('correctDelivery', $order) ?? false),
            'canResolveQuantity' => $isConfirmed && ($user?->can('resolveQuantity', $order) ?? false),
            'canReceiveReturn' => $isConfirmed && ($user?->can('receiveReturn', $order) ?? false),
            'canRecordPayment' => $isConfirmed && ($user?->can('recordPayment', $order) ?? false),
            'canReviewPayment' => $isConfirmed && ($user?->can('reviewPayment', $order) ?? false),
            'paidAmount' => $this->payments->paidAmount($order),
            'outstandingAmount' => $this->payments->outstandingAmount($order),
            'openPayment' => $this->payments->openPayment($order),
        ]);
    }

    public function fulfil(FulfilOrderRequest $request, Order $order): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();

        try {
            $batch = $this->fulfilment->fulfil($business, $order, $request->user(), [
                'lines' => $data['lines'],
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
        } catch (FulfilmentException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withErrors(['fulfil' => $exception->getMessage()]);
        }

        return redirect()
            ->route('orders.show', $order)
            ->with('success', 'Fulfilment batch #'.$batch->id.' recorded. Stock was issued through inventory.');
    }

    public function confirm(Order $order): RedirectResponse
    {
        $this->authorize('confirm', $order);

        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        try {
            $confirmed = $this->orders->confirm($business, $order, request()->user());
        } catch (OrderInsufficientStockException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withErrors(['confirm' => $exception->getMessage()]);
        } catch (OrderException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withErrors(['confirm' => $exception->getMessage()]);
        }

        $this->securityAudit->record(
            'order.confirmed',
            request()->user(),
            $business,
            ['order_id' => $confirmed->id],
        );

        return redirect()
            ->route('orders.show', $confirmed)
            ->with('success', 'Order confirmed. Stock was not deducted — fulfilment issues stock later.');
    }
}
