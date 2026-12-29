<?php

namespace App\Domain\Delivery\Services;

use App\Domain\Attribution\Services\DeliveredOrderConversionRecorder;
use App\Domain\Businesses\Models\Business;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderQuantityResolution;
use App\Domain\Orders\Models\OrderQuantityResolutionLine;
use App\Domain\Orders\Services\OrderLifecycleEventService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Append-only resolution of quantity that will never be issued.
 *
 * Resolved units only become terminal for delivery completion: they are not
 * delivered, add nothing to the Purchase value and change neither
 * `orders.status`, stock, payment status, order total nor amount due. Fulfilment
 * state and completed-sales reporting are unchanged. A financial adjustment or
 * cancellation cannot be represented here and is rejected.
 */
class OrderQuantityResolutionService
{
    /** Request keys that would imply a financial or order-state change. */
    public const UNSUPPORTED_KEYS = [
        'amount', 'adjustment_amount', 'refund', 'refund_amount', 'total', 'subtotal',
        'unit_price', 'line_total', 'status', 'payment_status', 'cancel_order', 'restock',
    ];

    public function __construct(
        private readonly DeliveredOrderConversionRecorder $conversions,
        private readonly OrderLifecycleEventService $events,
        private readonly OrderDeliveryService $deliveries,
        private readonly DeliveryLedger $ledger,
    ) {}

    /**
     * @param  array{
     *     lines: list<array{order_item_id: int|string, quantity: int|string}>,
     *     reason?: ?string,
     *     notes?: ?string,
     *     idempotency_key?: ?string,
     * }  $input
     *
     * @throws DeliveryOutcomeException
     */
    public function resolve(Business $business, Order $order, User $actor, array $input): OrderQuantityResolution
    {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new DeliveryOutcomeException('order_not_in_business', 'Order does not belong to this business.');
        }

        foreach (self::UNSUPPORTED_KEYS as $key) {
            if (array_key_exists($key, $input)) {
                throw new DeliveryOutcomeException('financial_adjustment_not_supported', 'Resolving unissued quantity cannot change amounts, payment, stock or order status.');
            }
        }

        $reason = $this->nullableString($input['reason'] ?? null, 120);
        if ($reason === null) {
            throw new DeliveryOutcomeException('reason_required', 'Enter a reason for resolving the unissued quantity.');
        }

        $notes = $this->nullableString($input['notes'] ?? null, 500);
        $requested = $this->normalizeLines($input['lines'] ?? null);
        $key = $this->nullableString($input['idempotency_key'] ?? null, 255) ?? 'quantity-resolution:'.Str::uuid()->toString();

        $existing = $this->findByKey($business, $key);
        if ($existing !== null) {
            return $this->replay($existing, $order, $requested);
        }

        $created = false;

        try {
            $resolution = DB::transaction(function () use ($business, $order, $actor, $reason, $notes, $requested, $key, &$created): OrderQuantityResolution {
                /** @var Order $locked */
                $locked = Order::query()
                    ->where('business_id', $business->id)
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = $this->findByKey($business, $key);
                if ($existing !== null) {
                    return $this->replay($existing, $locked, $requested);
                }

                if ($locked->status !== OrderStatus::Confirmed) {
                    throw new DeliveryOutcomeException('order_not_confirmed', 'Only confirmed orders can resolve unissued quantity.');
                }

                /** @var Collection<int, OrderItem> $items */
                $items = OrderItem::query()
                    ->where('order_id', $locked->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $this->ledger->assertReconciled($locked, $items);

                foreach ($requested as $itemId => $quantity) {
                    /** @var OrderItem|null $item */
                    $item = $items->get($itemId);

                    if ($item === null) {
                        throw new DeliveryOutcomeException('line_not_in_order', "Order line #{$itemId} does not belong to this order.");
                    }

                    if ($quantity > $item->fulfillableQuantity()) {
                        throw new DeliveryOutcomeException('quantity_exceeds_unissued', sprintf(
                            'Cannot resolve %d for line #%d: only %d unit(s) are not yet issued or resolved.',
                            $quantity,
                            $itemId,
                            $item->fulfillableQuantity(),
                        ));
                    }
                }

                $resolution = OrderQuantityResolution::query()->create([
                    'business_id' => $business->id,
                    'order_id' => $locked->id,
                    'resolved_by_user_id' => $actor->id,
                    'idempotency_key' => $key,
                    'occurred_at' => CarbonImmutable::now(),
                    'reason' => $reason,
                    'notes' => $notes,
                ]);

                foreach ($requested as $itemId => $quantity) {
                    OrderQuantityResolutionLine::query()->create([
                        'order_quantity_resolution_id' => $resolution->id,
                        'order_item_id' => $itemId,
                        'quantity' => $quantity,
                    ]);

                    /** @var OrderItem $item */
                    $item = $items->get($itemId);
                    $item->resolved_unfulfilled_quantity = (int) $item->resolved_unfulfilled_quantity + $quantity;
                    $item->save();
                }

                $locked->setRelation('items', $items->values());

                $deliveredAt = $locked->isDeliveryComplete() ? $this->deliveries->latestDeliveredAt($locked) : null;
                if ($deliveredAt !== null) {
                    $this->conversions->recordDeliveredOrder($business, $locked, $deliveredAt);
                }

                $created = true;

                return $resolution->load('lines');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findByKey($business, $key);

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $order, $requested);
        }

        if ($created) {
            $this->events->record(
                $business,
                OrderLifecycleEventType::QuantityResolved,
                $order,
                [
                    'order_quantity_resolution_id' => (int) $resolution->id,
                    'quantity' => (int) $resolution->lines->sum('quantity'),
                    'reason' => $reason,
                ],
                $actor,
            );
        }

        return $resolution;
    }

    /**
     * @param  array<int, int>  $requested
     */
    private function replay(OrderQuantityResolution $existing, Order $order, array $requested): OrderQuantityResolution
    {
        $existing->loadMissing('lines');

        $existingLines = [];
        foreach ($existing->lines as $line) {
            $existingLines[(int) $line->order_item_id] = (int) $line->quantity;
        }
        ksort($existingLines);

        if ((int) $existing->order_id !== (int) $order->id || $existingLines !== $requested) {
            throw new DeliveryOutcomeException('idempotency_conflict', 'This submission key was already used for a different resolution.');
        }

        return $existing;
    }

    private function findByKey(Business $business, string $key): ?OrderQuantityResolution
    {
        return OrderQuantityResolution::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $key)
            ->with('lines')
            ->first();
    }

    /**
     * @return array<int, int> order_item_id => quantity (ascending by id)
     */
    private function normalizeLines(mixed $lines): array
    {
        if (! is_array($lines) || $lines === []) {
            throw new DeliveryOutcomeException('lines_required', 'Enter a quantity for at least one line.');
        }

        $normalized = [];

        foreach ($lines as $line) {
            $itemId = is_array($line) ? ($line['order_item_id'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;

            if (! $this->isPositiveInt($itemId)) {
                throw new DeliveryOutcomeException('invalid_line', 'Order line is invalid.');
            }

            if (! $this->isPositiveInt($quantity)) {
                throw new DeliveryOutcomeException('invalid_quantity', 'Quantity must be a positive whole number.');
            }

            $itemId = (int) $itemId;
            $normalized[$itemId] = ($normalized[$itemId] ?? 0) + (int) $quantity;
        }

        ksort($normalized);

        return $normalized;
    }

    private function isPositiveInt(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0;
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
