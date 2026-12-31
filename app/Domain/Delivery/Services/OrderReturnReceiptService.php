<?php

namespace App\Domain\Delivery\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Models\OrderDeliveryOutcomeLine;
use App\Domain\Delivery\Models\OrderReturnReceipt;
use App\Domain\Delivery\Models\OrderReturnReceiptLine;
use App\Domain\Inventory\Exceptions\InventoryException;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderLifecycleEventService;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LD-13 return receipt after a failed delivery.
 *
 * A failed delivery never restocks. Goods may return to available stock only
 * when they were physically received and approved as sellable. Unsellable
 * received units are recorded and stay out of stock. Order status, payment
 * and totals are unchanged. Refunds are not recorded here.
 */
class OrderReturnReceiptService
{
    /** Request keys that would imply a financial, refund or order-state change. */
    public const UNSUPPORTED_KEYS = [
        'amount', 'adjustment_amount', 'refund', 'refund_amount', 'total', 'subtotal',
        'unit_price', 'line_total', 'status', 'payment_status', 'cancel_order',
    ];

    public function __construct(
        private readonly DeliveryLedger $ledger,
        private readonly OrderDeliveryService $deliveries,
        private readonly StockMovementService $stock,
        private readonly OrderLifecycleEventService $events,
    ) {}

    /**
     * @param  array{
     *     lines: list<array{order_item_id: int|string, received_quantity: int|string, sellable_quantity: int|string}>,
     *     occurred_at?: CarbonInterface,
     *     reason?: ?string,
     *     notes?: ?string,
     *     idempotency_key?: ?string,
     * }  $input
     *
     * @throws DeliveryOutcomeException
     */
    public function receive(Business $business, Order $order, User $actor, int $failedOutcomeId, array $input): OrderReturnReceipt
    {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new DeliveryOutcomeException('order_not_in_business', 'Order does not belong to this business.');
        }

        foreach (self::UNSUPPORTED_KEYS as $key) {
            if (array_key_exists($key, $input)) {
                throw new DeliveryOutcomeException('financial_adjustment_not_supported', 'A return receipt cannot change amounts, payment, refunds or order status.');
            }
        }

        $reason = $this->nullableString($input['reason'] ?? null, 120);
        if ($reason === null) {
            throw new DeliveryOutcomeException('reason_required', 'Enter a reason for the return receipt.');
        }

        $notes = $this->nullableString($input['notes'] ?? null, 500);
        $occurredAt = isset($input['occurred_at'])
            ? CarbonImmutable::instance($input['occurred_at'])
            : CarbonImmutable::now();
        $this->assertOccurredAtAllowed($occurredAt);

        $requested = $this->normalizeLines($input['lines'] ?? null);
        $key = $this->nullableString($input['idempotency_key'] ?? null, 255) ?? 'return-receipt:'.Str::uuid()->toString();

        $existing = $this->findByKey($business, $key);
        if ($existing !== null) {
            return $this->replay($existing, $order, $failedOutcomeId, $requested);
        }

        $created = false;

        try {
            $receipt = DB::transaction(function () use (
                $business, $order, $actor, $failedOutcomeId, $occurredAt, $reason, $notes, $requested, $key, &$created,
            ): OrderReturnReceipt {
                /** @var Order $locked */
                $locked = Order::query()
                    ->where('business_id', $business->id)
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = $this->findByKey($business, $key);
                if ($existing !== null) {
                    return $this->replay($existing, $locked, $failedOutcomeId, $requested);
                }

                if ($locked->status !== OrderStatus::Confirmed) {
                    throw new DeliveryOutcomeException('order_not_confirmed', 'Only confirmed orders can record a return receipt.');
                }

                /** @var Collection<int, OrderItem> $items */
                $items = OrderItem::query()
                    ->where('order_id', $locked->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $this->ledger->assertReconciled($locked, $items);

                /** @var OrderDeliveryOutcome|null $failed */
                $failed = OrderDeliveryOutcome::query()
                    ->where('business_id', $business->id)
                    ->where('order_id', $locked->id)
                    ->whereKey($failedOutcomeId)
                    ->with('lines')
                    ->first();

                if ($failed === null) {
                    throw new DeliveryOutcomeException('outcome_not_found', 'The failed delivery was not found on this order.');
                }

                if ($failed->outcome !== DeliveryOutcome::Failed) {
                    throw new DeliveryOutcomeException('not_a_failed_outcome', 'A return receipt can only be recorded against a failed delivery.');
                }

                if ($this->deliveries->isFailedOutcomeVoided($failed)) {
                    throw new DeliveryOutcomeException('already_voided', 'This failed delivery was voided and cannot receive a return.');
                }

                if ($occurredAt->lessThan(CarbonImmutable::instance($failed->occurred_at)->startOfMinute())) {
                    throw new DeliveryOutcomeException('occurred_before_failure', 'A return receipt cannot be earlier than the failed attempt.');
                }

                $remaining = $this->remainingReturnable($failed);

                foreach ($requested as $itemId => $quantities) {
                    /** @var OrderItem|null $item */
                    $item = $items->get($itemId);

                    if ($item === null || ! isset($remaining[$itemId])) {
                        throw new DeliveryOutcomeException('line_not_in_outcome', "Order line #{$itemId} was not part of this failed delivery.");
                    }

                    if ($quantities['received'] > $remaining[$itemId]
                        || $quantities['received'] > $item->returnableFailedQuantity()) {
                        throw new DeliveryOutcomeException('quantity_exceeds_failed', sprintf(
                            'Cannot receive %d for line #%d: only %d unit(s) of this failed delivery can still be returned.',
                            $quantities['received'],
                            $itemId,
                            max(0, min($remaining[$itemId], $item->returnableFailedQuantity())),
                        ));
                    }

                    if ($item->product_variant_id === null) {
                        throw new DeliveryOutcomeException('variant_missing', "Order line #{$itemId} has no product variant.");
                    }
                }

                $receipt = OrderReturnReceipt::query()->create([
                    'business_id' => $business->id,
                    'order_id' => $locked->id,
                    'order_delivery_outcome_id' => $failed->id,
                    'recorded_by_user_id' => $actor->id,
                    'idempotency_key' => $key,
                    'occurred_at' => $occurredAt,
                    'reason' => $reason,
                    'notes' => $notes,
                ]);

                foreach ($requested as $itemId => $quantities) {
                    /** @var OrderItem $item */
                    $item = $items->get($itemId);
                    $movementId = null;

                    if ($quantities['sellable'] > 0) {
                        $variant = ProductVariant::query()->whereKey($item->product_variant_id)->first();
                        if ($variant === null) {
                            throw new DeliveryOutcomeException('variant_missing', "Order line #{$itemId} has no product variant.");
                        }

                        try {
                            $movement = $this->stock->receive($business, $variant, [
                                'quantity' => $quantities['sellable'],
                                'reason' => 'Return receipt: sellable goods received after failed delivery',
                                'reference' => 'order-return-receipt:'.$receipt->id.':item:'.$itemId,
                                'idempotency_key' => $key.':item:'.$itemId,
                                'user' => $actor,
                            ]);
                        } catch (InventoryException $exception) {
                            throw new DeliveryOutcomeException('stock_receive_failed', $exception->getMessage());
                        }

                        $movementId = $movement->id;
                    }

                    OrderReturnReceiptLine::query()->create([
                        'order_return_receipt_id' => $receipt->id,
                        'order_item_id' => $itemId,
                        'received_quantity' => $quantities['received'],
                        'sellable_quantity' => $quantities['sellable'],
                        'stock_movement_id' => $movementId,
                    ]);

                    $item->returned_quantity = (int) $item->returned_quantity + $quantities['received'];
                    $item->sellable_returned_quantity = (int) $item->sellable_returned_quantity + $quantities['sellable'];
                    $item->save();
                }

                $created = true;

                return $receipt->load('lines');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findByKey($business, $key);

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $order, $failedOutcomeId, $requested);
        }

        if ($created) {
            $this->events->record(
                $business,
                OrderLifecycleEventType::ReturnReceived,
                $order,
                [
                    'order_return_receipt_id' => (int) $receipt->id,
                    'order_delivery_outcome_id' => $failedOutcomeId,
                    'received_quantity' => (int) $receipt->lines->sum('received_quantity'),
                    'sellable_quantity' => (int) $receipt->lines->sum('sellable_quantity'),
                    'reason' => $reason,
                ],
                $actor,
            );
        }

        return $receipt;
    }

    /**
     * Units of this failed outcome that are not yet re-delivered or received back.
     *
     * @return array<int, int> order_item_id => remaining quantity
     */
    public function remainingReturnable(OrderDeliveryOutcome $failed): array
    {
        $failedPerItem = $failed->lines
            ->mapWithKeys(fn (OrderDeliveryOutcomeLine $line): array => [(int) $line->order_item_id => (int) $line->quantity])
            ->all();

        $redelivered = $this->deliveries->activeRedeliveredQuantities($failed);
        $returned = $this->returnedQuantities($failed);
        $remaining = [];

        foreach ($failedPerItem as $itemId => $quantity) {
            $left = $quantity - ($redelivered[$itemId] ?? 0) - ($returned[$itemId] ?? 0);
            if ($left > 0) {
                $remaining[$itemId] = $left;
            }
        }

        return $remaining;
    }

    /**
     * @return array<int, int>
     */
    public function returnedQuantities(OrderDeliveryOutcome $failed): array
    {
        $rows = DB::table('order_return_receipt_lines')
            ->join('order_return_receipts', 'order_return_receipts.id', '=', 'order_return_receipt_lines.order_return_receipt_id')
            ->where('order_return_receipts.business_id', $failed->business_id)
            ->where('order_return_receipts.order_id', $failed->order_id)
            ->where('order_return_receipts.order_delivery_outcome_id', $failed->id)
            ->groupBy('order_return_receipt_lines.order_item_id')
            ->selectRaw('order_return_receipt_lines.order_item_id as item_id, SUM(order_return_receipt_lines.received_quantity) as qty')
            ->pluck('qty', 'item_id');

        $returned = [];
        foreach ($rows as $itemId => $qty) {
            $returned[(int) $itemId] = (int) $qty;
        }

        return $returned;
    }

    public function hasReceiptsForOutcome(OrderDeliveryOutcome $failed): bool
    {
        return OrderReturnReceipt::query()
            ->where('business_id', $failed->business_id)
            ->where('order_id', $failed->order_id)
            ->where('order_delivery_outcome_id', $failed->id)
            ->exists();
    }

    /**
     * @param  array<int, array{received: int, sellable: int}>  $requested
     */
    private function replay(OrderReturnReceipt $existing, Order $order, int $failedOutcomeId, array $requested): OrderReturnReceipt
    {
        $existing->loadMissing('lines');

        $existingLines = [];
        foreach ($existing->lines as $line) {
            $existingLines[(int) $line->order_item_id] = [
                'received' => (int) $line->received_quantity,
                'sellable' => (int) $line->sellable_quantity,
            ];
        }
        ksort($existingLines);

        if ((int) $existing->order_id !== (int) $order->id
            || (int) $existing->order_delivery_outcome_id !== $failedOutcomeId
            || $existingLines !== $requested) {
            throw new DeliveryOutcomeException('idempotency_conflict', 'This submission key was already used for a different return receipt.');
        }

        return $existing;
    }

    private function findByKey(Business $business, string $key): ?OrderReturnReceipt
    {
        return OrderReturnReceipt::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $key)
            ->with('lines')
            ->first();
    }

    /**
     * @return array<int, array{received: int, sellable: int}>
     */
    private function normalizeLines(mixed $lines): array
    {
        if (! is_array($lines) || $lines === []) {
            throw new DeliveryOutcomeException('lines_required', 'Enter a received quantity for at least one line.');
        }

        $normalized = [];

        foreach ($lines as $line) {
            $itemId = is_array($line) ? ($line['order_item_id'] ?? null) : null;
            $received = is_array($line) ? ($line['received_quantity'] ?? null) : null;
            $sellable = is_array($line) ? ($line['sellable_quantity'] ?? 0) : 0;

            if (! $this->isPositiveInt($itemId)) {
                throw new DeliveryOutcomeException('invalid_line', 'Return receipt line order item is invalid.');
            }

            if (! $this->isPositiveInt($received)) {
                throw new DeliveryOutcomeException('invalid_quantity', 'Received quantity must be a positive whole number.');
            }

            if (! $this->isNonNegativeInt($sellable)) {
                throw new DeliveryOutcomeException('invalid_quantity', 'Sellable quantity must be a whole number of zero or more.');
            }

            $itemId = (int) $itemId;
            $received = (int) $received;
            $sellable = (int) $sellable;

            if ($sellable > $received) {
                throw new DeliveryOutcomeException('sellable_exceeds_received', 'Sellable quantity cannot exceed the quantity physically received.');
            }

            if (isset($normalized[$itemId])) {
                $received += $normalized[$itemId]['received'];
                $sellable += $normalized[$itemId]['sellable'];
            }

            $normalized[$itemId] = ['received' => $received, 'sellable' => $sellable];
        }

        ksort($normalized);

        return $normalized;
    }

    private function assertOccurredAtAllowed(CarbonImmutable $occurredAt): void
    {
        $now = CarbonImmutable::now();

        if ($occurredAt->greaterThan($now->addSeconds(OrderDeliveryService::FUTURE_TOLERANCE_SECONDS))) {
            throw new DeliveryOutcomeException('occurred_at_in_future', 'Return receipt time cannot be in the future.');
        }

        if ($occurredAt->lessThan($now->subDays(OrderDeliveryService::MAX_BACKDATE_DAYS))) {
            throw new DeliveryOutcomeException('occurred_at_too_old', 'Return receipt time cannot be more than '.OrderDeliveryService::MAX_BACKDATE_DAYS.' days ago.');
        }
    }

    private function isPositiveInt(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0;
    }

    private function isNonNegativeInt(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0;
        }

        return is_string($value) && ctype_digit($value);
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : mb_substr($normalized, 0, $max);
    }
}
