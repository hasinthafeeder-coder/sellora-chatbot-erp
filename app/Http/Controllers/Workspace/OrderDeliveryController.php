<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Services\DeliveryCorrectionResult;
use App\Domain\Delivery\Services\OrderDeliveryService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orders\RecordDeliveryRequest;
use App\Http\Requests\Orders\RedeliverOutcomeRequest;
use App\Http\Requests\Orders\VoidDeliveryOutcomeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrderDeliveryController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly OrderService $orders,
        private readonly OrderDeliveryService $deliveries,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    public function store(RecordDeliveryRequest $request, Order $order): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();
        $timezone = $business->timezone ?: config('app.timezone', 'Asia/Colombo');

        $occurredAt = ($data['occurred_at'] ?? null) !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['occurred_at'], $timezone)->setTimezone(config('app.timezone'))
            : CarbonImmutable::now();

        $key = ($data['idempotency_key'] ?? null) !== null ? 'staff:'.$data['idempotency_key'] : null;

        try {
            $outcome = $this->deliveries->recordOutcome($business, $order, [
                'outcome' => $data['outcome'],
                'source' => DeliverySource::Staff,
                'actor' => $request->user(),
                'lines' => $data['lines'],
                'occurred_at' => $occurredAt,
                'reason' => $data['reason'] ?? null,
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $key,
            ]);
        } catch (DeliveryOutcomeException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withInput($request->only(['outcome', 'occurred_at', 'reason', 'notes']))
                ->withErrors(['delivery' => $exception->getMessage()]);
        }

        $this->securityAudit->record(
            'order.delivery_recorded',
            $request->user(),
            $business,
            [
                'order_id' => $order->id,
                'order_delivery_outcome_id' => $outcome->id,
                'outcome' => $outcome->outcome->value,
            ],
        );

        $message = $outcome->outcome === DeliveryOutcome::Delivered
            ? 'Delivery recorded. Stock was not changed.'
            : 'Failed delivery recorded. Stock was not restored — failed goods need a separate return check.';

        return redirect()
            ->route('orders.show', $order)
            ->with('success', $message);
    }

    public function void(VoidDeliveryOutcomeRequest $request, Order $order, int $outcome): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();

        try {
            $result = $this->deliveries->voidOutcome($business, $order, $request->user(), $outcome, [
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => ($data['idempotency_key'] ?? null) !== null ? 'staff:'.$data['idempotency_key'] : null,
            ]);
        } catch (DeliveryOutcomeException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withErrors(['delivery_correction' => $exception->getMessage()]);
        }

        return $this->afterCorrection($request, $business, $order, $result, 'order.delivery_voided', 'Delivery outcome voided. The original record is kept and stock was not changed.');
    }

    public function redeliver(RedeliverOutcomeRequest $request, Order $order, int $outcome): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();
        $timezone = $business->timezone ?: config('app.timezone', 'Asia/Colombo');

        $occurredAt = ($data['occurred_at'] ?? null) !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $data['occurred_at'], $timezone)->setTimezone(config('app.timezone'))
            : CarbonImmutable::now();

        try {
            $result = $this->deliveries->recordRedelivery($business, $order, $request->user(), $outcome, [
                'lines' => $data['lines'],
                'occurred_at' => $occurredAt,
                'reason' => $data['reason'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => ($data['idempotency_key'] ?? null) !== null ? 'staff:'.$data['idempotency_key'] : null,
            ]);
        } catch (DeliveryOutcomeException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withErrors(['delivery_correction' => $exception->getMessage()]);
        }

        return $this->afterCorrection($request, $business, $order, $result, 'order.delivery_redelivered', 'Re-delivery recorded. Stock was not changed.');
    }

    private function afterCorrection(
        Request $request,
        Business $business,
        Order $order,
        DeliveryCorrectionResult $result,
        string $auditEvent,
        string $message,
    ): RedirectResponse {
        if (! $result->replayed) {
            $this->securityAudit->record(
                $auditEvent,
                $request->user(),
                $business,
                [
                    'order_id' => $order->id,
                    'order_delivery_outcome_id' => $result->outcome->id,
                    'corrects_outcome_id' => $result->outcome->corrects_outcome_id,
                    'conversion' => $result->conversion,
                ],
            );
        }

        if ($result->requiresReview()) {
            $message .= ' The Meta Purchase for this order was already sent or attempted and was not changed; a staff review item was opened.';
        }

        return redirect()
            ->route('orders.show', $order)
            ->with('success', $message);
    }
}
