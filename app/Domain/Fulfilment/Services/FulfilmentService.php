<?php

namespace App\Domain\Fulfilment\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Fulfilment\Enums\FulfilmentBatchStatus;
use App\Domain\Fulfilment\Exceptions\FulfilmentException;
use App\Domain\Fulfilment\Models\FulfilmentBatch;
use App\Domain\Fulfilment\Models\FulfilmentBatchLine;
use App\Domain\Inventory\Exceptions\InventoryException;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderLifecycleEventService;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Task 32 Phase B — partial fulfilment with transactional stock issue (Decision 7 / §7.2).
 *
 * This is the only order-driven path that issues stock. Confirmation never
 * deducts stock. Every stock change goes through StockMovementService::issue().
 *
 * Idempotency (tenant-scoped `(business_id, idempotency_key)`):
 * - Non-null key: replay with the same order and line quantities returns the
 *   existing batch without issuing stock again; a different payload is rejected.
 * - Null key: each call is a new batch (movement keys derive from the batch id).
 */
class FulfilmentService
{
    public function __construct(
        private readonly StockMovementService $stock,
        private readonly OrderLifecycleEventService $events,
    ) {}

    /**
     * @param  array{
     *     lines: list<array{order_item_id: int|string, quantity: int|string}>,
     *     idempotency_key?: ?string,
     * }  $input
     *
     * @throws FulfilmentException
     */
    public function fulfil(Business $business, Order $order, User $actor, array $input): FulfilmentBatch
    {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new FulfilmentException('Order does not belong to this business.');
        }

        $batchKey = $this->nullableString($input['idempotency_key'] ?? null);
        $requested = $this->normalizeRequestedLines($input['lines'] ?? []);

        if ($batchKey !== null) {
            $existing = $this->findByKey($business, $batchKey);

            if ($existing !== null) {
                return $this->replay($existing, $order, $requested);
            }
        }

        $created = false;

        try {
            $result = DB::transaction(function () use ($business, $order, $actor, $batchKey, $requested, &$created): FulfilmentBatch {
                /** @var Order $locked */
                $locked = Order::query()
                    ->where('business_id', $business->id)
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($batchKey !== null) {
                    $existing = $this->findByKey($business, $batchKey);

                    if ($existing !== null) {
                        return $this->replay($existing, $locked, $requested);
                    }
                }

                if ($locked->status !== OrderStatus::Confirmed) {
                    throw new FulfilmentException('Only confirmed orders can be fulfilled.');
                }

                /** @var Collection<int, OrderItem> $items */
                $items = OrderItem::query()
                    ->where('order_id', $locked->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($requested as $itemId => $quantity) {
                    /** @var OrderItem|null $item */
                    $item = $items->get($itemId);

                    if ($item === null) {
                        throw new FulfilmentException("Order line #{$itemId} does not belong to this order.");
                    }

                    $outstanding = $item->outstandingQuantity();

                    if ($quantity > $outstanding) {
                        throw new FulfilmentException(sprintf(
                            'Cannot fulfil %d of line #%d: only %d outstanding.',
                            $quantity,
                            $itemId,
                            $outstanding,
                        ));
                    }
                }

                // Lock variants in a stable order to avoid deadlocks between batches.
                $variantIds = $items->only(array_keys($requested))
                    ->pluck('product_variant_id')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $variants = ProductVariant::query()
                    ->whereIn('id', $variantIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $batch = FulfilmentBatch::query()->create([
                    'business_id' => $business->id,
                    'order_id' => $locked->id,
                    'status' => FulfilmentBatchStatus::Open->value,
                    'created_by_user_id' => $actor->id,
                    'idempotency_key' => $batchKey,
                ]);

                foreach ($requested as $itemId => $quantity) {
                    /** @var OrderItem $item */
                    $item = $items->get($itemId);
                    $variant = $variants->get($item->product_variant_id);

                    if ($variant === null) {
                        throw new FulfilmentException("Product variant for order line #{$itemId} no longer exists.");
                    }

                    $line = FulfilmentBatchLine::query()->create([
                        'fulfilment_batch_id' => $batch->id,
                        'order_item_id' => $item->id,
                        'product_variant_id' => $variant->id,
                        'quantity' => $quantity,
                        'stock_movement_id' => null,
                    ]);

                    try {
                        $movement = $this->stock->issue($business, $variant, [
                            'quantity' => $quantity,
                            'reason' => 'Order fulfilment',
                            'reference' => "fulfilment:{$batch->id}:line:{$item->id}",
                            'idempotency_key' => $this->movementKey($batch, $batchKey, $item->id),
                            'user' => $actor,
                        ]);
                    } catch (InventoryException $exception) {
                        throw new FulfilmentException(
                            'Stock could not be issued for order line #'.$item->id.': '.$exception->getMessage(),
                            0,
                            $exception,
                        );
                    }

                    $line->stock_movement_id = $movement->id;
                    $line->save();

                    $item->fulfilled_quantity = (int) $item->fulfilled_quantity + $quantity;
                    $item->save();
                }

                $batch->status = FulfilmentBatchStatus::Completed;
                $batch->save();

                $created = true;

                return $batch->load('lines');
            });

            if ($created) {
                // Best-effort, after commit: an event failure never undoes the stock issue.
                $this->events->record(
                    $business,
                    OrderLifecycleEventType::FulfilmentBatchCreated,
                    $order,
                    [
                        'fulfilment_batch_id' => (int) $result->id,
                        'line_count' => $result->lines->count(),
                        'quantity' => (int) $result->lines->sum('quantity'),
                    ],
                    $actor,
                );
            }

            return $result;
        } catch (UniqueConstraintViolationException $exception) {
            // Re-query outside the rolled-back transaction (Postgres aborted-tx safe).
            if ($batchKey === null) {
                throw $exception;
            }

            $existing = $this->findByKey($business, $batchKey);

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $order, $requested);
        }
    }

    /**
     * Quantity per order item that is still outstanding (ordered - fulfilled).
     *
     * @return array<int, int> order_item_id => outstanding
     */
    public function outstandingByItem(Order $order): array
    {
        $order->loadMissing('items');

        $outstanding = [];
        foreach ($order->items as $item) {
            $outstanding[(int) $item->id] = $item->outstandingQuantity();
        }

        return $outstanding;
    }

    /**
     * @param  array<int, int>  $requested
     */
    private function replay(FulfilmentBatch $existing, Order $order, array $requested): FulfilmentBatch
    {
        $existing->loadMissing('lines');

        $existingLines = [];
        foreach ($existing->lines as $line) {
            $existingLines[(int) $line->order_item_id] = ($existingLines[(int) $line->order_item_id] ?? 0) + (int) $line->quantity;
        }

        ksort($existingLines);
        $incoming = $requested;
        ksort($incoming);

        if ((int) $existing->order_id !== (int) $order->id || $existingLines !== $incoming) {
            throw new FulfilmentException('Idempotency key was already used for a different fulfilment.');
        }

        return $existing;
    }

    private function findByKey(Business $business, string $key): ?FulfilmentBatch
    {
        return FulfilmentBatch::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $key)
            ->with('lines')
            ->first();
    }

    private function movementKey(FulfilmentBatch $batch, ?string $batchKey, int $orderItemId): string
    {
        return $batchKey !== null
            ? "fulfilment:{$batchKey}:line:{$orderItemId}"
            : "fulfilment-batch:{$batch->id}:line:{$orderItemId}";
    }

    /**
     * Merge duplicate lines per order item; every quantity must be a positive integer.
     *
     * @return array<int, int> order_item_id => quantity (ascending by id)
     */
    private function normalizeRequestedLines(mixed $lines): array
    {
        if (! is_array($lines) || $lines === []) {
            throw new FulfilmentException('Add at least one fulfilment line.');
        }

        $normalized = [];

        foreach ($lines as $line) {
            $itemId = is_array($line) ? ($line['order_item_id'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;

            if (! $this->isPositiveInt($itemId)) {
                throw new FulfilmentException('Fulfilment line order item is invalid.');
            }

            if (! $this->isPositiveInt($quantity)) {
                throw new FulfilmentException('Fulfilment quantity must be a positive integer.');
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

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }
}
