<?php

namespace App\Domain\Orders\Services;

use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Domain\Customers\Models\Customer;
use App\Domain\FollowUps\Services\ConversationFollowUpService;
use App\Domain\Orders\Data\OrderProposalValidationResult;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Exceptions\OrderInsufficientStockException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Support\Money;
use App\Domain\Orders\Support\NegotiatedPriceGuard;
use App\Domain\Orders\Support\OrderLineResolver;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\StaffInbox\Services\StaffInboxService;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Business-scoped sales order foundation.
 *
 * Controllers and AI must not persist orders or invent prices/totals.
 * Draft / proposed creation does not mutate inventory.
 * Confirmation validates/freezes an order and does not deduct stock; stock is
 * deducted at fulfilment issue (SELLORA_SALES_LIFECYCLE_DECISIONS_V1 LD-2/LD-6).
 *
 * Idempotency (tenant-scoped `(business_id, idempotency_key)`):
 * - Non-null key: equivalent replay returns the existing order; materially
 *   different commercial payloads are rejected (StockMovementService parity).
 * - Null / blank key: each call creates a new order. Keys are optional for
 *   backward compatibility with existing callers; they are not made mandatory.
 * - Unique-constraint races re-load the winner and apply the same replay check.
 */
class OrderService
{
    public function __construct(
        private readonly OrderLineResolver $lines,
        private readonly OrderProposalValidator $proposals,
        private readonly DeliveryFeeResolver $deliveryFees,
        private readonly StaffInboxService $staffInbox,
        private readonly HumanHandoverService $handover,
        private readonly OrderPaymentService $payments,
        private readonly OrderLifecycleEventService $events,
        private readonly ConversationAttributionService $attributions,
        private readonly ConversationFollowUpService $followUps,
        private readonly NegotiatedPriceGuard $negotiation = new NegotiatedPriceGuard,
    ) {}

    /**
     * @param  array{status?: ?string, payment_status?: ?string}  $filters  Unknown values are ignored.
     * @return LengthAwarePaginator<int, Order>
     */
    public function paginateForBusiness(Business $business, int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        $query = Order::query()
            ->where('business_id', $business->id)
            ->with(['customer', 'items'])
            ->withCount('items');

        $status = OrderStatus::tryFrom((string) ($filters['status'] ?? ''));
        if ($status !== null) {
            $query->where('status', $status->value);
        }

        $paymentStatus = OrderPaymentState::tryFrom((string) ($filters['payment_status'] ?? ''));
        if ($paymentStatus !== null) {
            $query->where('payment_status', $paymentStatus->value);
        }

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function assertBelongsToBusiness(Business $business, Order $order): void
    {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new OrderException('Order does not belong to this business.');
        }
    }

    /**
     * Sellable variants for the create-order UI (display only; prices are re-resolved on store).
     *
     * @return Collection<int, ProductVariant>
     */
    public function sellableVariantsForBusiness(Business $business): Collection
    {
        return ProductVariant::query()
            ->where('is_available', true)
            ->whereHas('product', function ($query) use ($business) {
                $query->where('business_id', $business->id)
                    ->where('is_active', true);
            })
            ->with(['product'])
            ->orderBy('sku')
            ->get();
    }

    /**
     * Active customers for the create-order UI.
     *
     * @return Collection<int, Customer>
     */
    public function activeCustomersForBusiness(Business $business): Collection
    {
        return Customer::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * Create a draft order with immutable commercial snapshots.
     *
     * Client-supplied prices/totals/business IDs are ignored. Catalog selling
     * prices are resolved server-side. Stock is not deducted.
     *
     * When an eligible customer is linked, name/phone snapshots are taken from
     * the Customer record at create time so history remains readable after rename
     * or soft-deactivate.
     *
     * @param  array{
     *     items: list<array{product_variant_id: int|string, quantity: int|string}>,
     *     customer_id?: int|string|null,
     *     customer_name?: ?string,
     *     customer_phone?: ?string,
     *     delivery_address?: ?string,
     *     payment_method?: ?string,
     *     delivery_fee_amount?: mixed,
     *     idempotency_key?: ?string,
     *     user?: ?User,
     * }  $input
     */
    public function createDraft(Business $business, array $input): Order
    {
        return $this->persistOrder($business, $input, OrderStatus::Draft, proposalPayload: null);
    }

    /**
     * Validate an untrusted proposal and, when valid, persist a `proposed` order.
     *
     * Invalid proposals are not persisted. A valid proposed order is never a
     * confirmed sale — staff must confirm via confirm().
     *
     * @param  array<string, mixed>  $proposal
     * @param  array{user?: ?User}  $meta
     */
    public function createProposed(Business $business, array $proposal, array $meta = []): Order
    {
        $result = $this->proposals->validate($business, $proposal);

        if (! $result->isValid()) {
            throw new OrderException(
                'Order proposal failed validation: '.implode(' ', $result->errors())
            );
        }

        return $this->persistValidatedProposed($business, $result, $meta['user'] ?? null);
    }

    /**
     * Persist a previously validated proposal as a `proposed` order.
     *
     * @throws OrderException when the result is invalid
     */
    public function persistValidatedProposed(
        Business $business,
        OrderProposalValidationResult $result,
        ?User $user = null,
    ): Order {
        if (! $result->isValid()) {
            throw new OrderException(
                'Order proposal failed validation: '.implode(' ', $result->errors())
            );
        }

        $sanitized = $result->sanitizedInput() ?? [];
        $sanitized['user'] = $user;

        return $this->persistOrder(
            $business,
            $sanitized,
            OrderStatus::Proposed,
            proposalPayload: $result->rawProposal(),
            preResolvedLines: [
                'items' => $result->items(),
                'subtotal' => $result->subtotal() ?? Money::zero(),
                'total' => $result->total() ?? Money::zero(),
            ],
        );
    }

    /**
     * Confirm a draft or proposed order (Task 32 Decision 1–5).
     *
     * Idempotent: already-confirmed orders for this business return unchanged.
     * Does not reserve or deduct stock. Does not collect payment.
     * Does not reprice lines or rewrite delivery fee snapshots.
     */
    public function confirm(Business $business, Order $order, User $actor): Order
    {
        $this->assertBelongsToBusiness($business, $order);

        $transitioned = false;

        try {
            $confirmed = DB::transaction(function () use ($business, $order, $actor, &$transitioned): Order {
                /** @var Order $locked */
                $locked = Order::query()
                    ->where('business_id', $business->id)
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->with(['items'])
                    ->firstOrFail();

                if ($locked->status === OrderStatus::Confirmed) {
                    return $locked->load(['items', 'customer', 'confirmedByUser']);
                }

                if (! $locked->status->isConfirmable()) {
                    throw new OrderException(
                        'Only draft or proposed orders can be confirmed.'
                    );
                }

                $this->assertSellableSnapshotsIntact($business, $locked);
                $this->assertStockAvailableForConfirm($business, $locked);

                $locked->status = OrderStatus::Confirmed;
                $locked->confirmed_at = now();
                $locked->confirmed_by_user_id = $actor->id;
                $locked->save();

                // Payment stays unpaid through confirm: only a pending record is
                // created (Decision 9). Confirmation never marks paid.
                $this->payments->ensurePendingPayment($business, $locked);

                $transitioned = true;

                return $locked->load(['items', 'customer', 'confirmedByUser']);
            });

            if ($transitioned) {
                // Best-effort, after commit: an event failure never undoes the confirmation.
                $this->events->record(
                    $business,
                    OrderLifecycleEventType::Confirmed,
                    $confirmed,
                    ['status' => $confirmed->status->value, 'total' => (string) $confirmed->total],
                    $actor,
                );
            }

            return $confirmed;
        } catch (OrderInsufficientStockException $exception) {
            // Inbox / handover persist outside the rolled-back confirm transaction.
            $inboxItem = $this->staffInbox->recordInsufficientStockForConfirm(
                $business,
                $order->fresh(['items']) ?? $order,
                $exception->shortfalls(),
                $actor,
            );

            $this->events->record(
                $business,
                OrderLifecycleEventType::InsufficientStockBlocked,
                $order,
                ['shortfall_lines' => count($exception->shortfalls())],
                $actor,
                staffInboxItemId: (int) $inboxItem->id,
            );

            if ($order->conversation_id !== null) {
                $conversation = Conversation::query()->find($order->conversation_id);
                if ($conversation !== null && (int) $conversation->business_id === (int) $business->id) {
                    try {
                        $this->handover->requestHandover(
                            $conversation,
                            HandoverReason::InsufficientStock,
                            $actor,
                            'Confirmation blocked: insufficient stock.',
                        );
                    } catch (InvalidArgumentException) {
                        // Resolved conversations cannot be handed over without reopen;
                        // inbox still records the stock issue.
                    }
                }
            }

            throw $exception;
        }
    }

    /**
     * Re-negotiate one line price while the order is still draft/proposed (REQ-NEG).
     *
     * Rejected after confirmation (prices are frozen) and for any price below the
     * variant's effective minimum selling price. Re-validates the line's own variant;
     * negotiated prices are never carried onto another variant. Delivery fee snapshot
     * is untouched; subtotal/total are recomputed from persisted line snapshots.
     */
    public function renegotiateLinePrice(
        Business $business,
        Order $order,
        int $orderItemId,
        mixed $negotiatedUnitPrice,
        User $actor,
    ): Order {
        $this->assertBelongsToBusiness($business, $order);

        return DB::transaction(function () use ($business, $order, $orderItemId, $negotiatedUnitPrice): Order {
            /** @var Order $locked */
            $locked = Order::query()
                ->where('business_id', $business->id)
                ->whereKey($order->id)
                ->lockForUpdate()
                ->with(['items'])
                ->firstOrFail();

            if (! $locked->status->isConfirmable()) {
                throw new OrderException(
                    'Prices can only be negotiated while the order is draft or proposed; confirmed orders are frozen.'
                );
            }

            /** @var OrderItem|null $item */
            $item = $locked->items->firstWhere('id', $orderItemId);

            if ($item === null) {
                throw new OrderException('Order line not found on this order.');
            }

            $variant = ProductVariant::query()
                ->with('product')
                ->whereKey($item->product_variant_id)
                ->lockForUpdate()
                ->first();

            if ($variant === null || $variant->product === null
                || (int) $variant->product->business_id !== (int) $business->id) {
                throw new OrderException('Order line references a variant outside this business.');
            }

            $listSnapshot = $item->is_negotiated && $item->list_unit_price !== null
                ? Money::of($item->list_unit_price, 'List unit price')
                : Money::of($item->unit_price, 'Unit price');

            $pricing = $this->negotiation->resolve($variant, $negotiatedUnitPrice, $listSnapshot);

            $item->unit_price = $pricing['unit_price'];
            $item->is_negotiated = $pricing['is_negotiated'];
            $item->list_unit_price = $pricing['list_unit_price'];
            $item->line_total = Money::multiply($pricing['unit_price'], (int) $item->quantity);
            $item->save();

            $subtotal = Money::zero();
            foreach ($locked->items as $line) {
                $subtotal = Money::add($subtotal, Money::of($line->line_total, 'Line total'));
            }

            $locked->subtotal = $subtotal;
            $locked->total = $locked->hasSnapshottedDeliveryFee()
                ? Money::add($subtotal, Money::of($locked->delivery_fee_amount, 'Delivery fee'))
                : $subtotal;
            $locked->save();

            return $locked->refresh()->load(['items', 'customer']);
        });
    }

    /**
     * @param  array{
     *     items: list<array{product_variant_id: int|string, quantity: int|string}>,
     *     customer_id?: int|string|null,
     *     customer_name?: ?string,
     *     customer_phone?: ?string,
     *     delivery_address?: ?string,
     *     payment_method?: ?string,
     *     delivery_fee_amount?: mixed,
     *     idempotency_key?: ?string,
     *     conversation_id?: int|null,
     *     user?: ?User,
     * }  $input
     * @param  array{
     *     items: list<array<string, mixed>>,
     *     subtotal: string,
     *     total: string
     * }|null  $preResolvedLines
     */
    private function persistOrder(
        Business $business,
        array $input,
        OrderStatus $status,
        ?array $proposalPayload,
        ?array $preResolvedLines = null,
    ): Order {
        if ($status !== OrderStatus::Draft && $status !== OrderStatus::Proposed) {
            throw new OrderException('Only draft or proposed orders may be created.');
        }

        $idempotencyKey = $this->nullableString($input['idempotency_key'] ?? null);

        if ($idempotencyKey !== null) {
            $existing = Order::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items', 'customer'])
                ->first();

            if ($existing !== null) {
                $this->assertIdempotentReplayMatches($existing, $input, $status);

                return $existing;
            }
        }

        $customer = $this->resolveOptionalCustomer($business, $input['customer_id'] ?? null);
        $customerName = $customer !== null
            ? $customer->name
            : $this->nullableString($input['customer_name'] ?? null);
        $customerPhone = $customer !== null
            ? $customer->phone
            : $this->nullableString($input['customer_phone'] ?? null);

        $lines = $preResolvedLines ?? $this->lines->resolve($business, $input['items'] ?? []);
        $deliveryFee = $this->deliveryFees->requireExplicitOrConfigured($business, $input);
        $subtotal = Money::of($lines['subtotal'], 'Subtotal');
        $total = $deliveryFee !== null
            ? Money::add($subtotal, $deliveryFee)
            : $subtotal;

        try {
            $persisted = DB::transaction(function () use (
                $business,
                $input,
                $lines,
                $subtotal,
                $deliveryFee,
                $total,
                $idempotencyKey,
                $customer,
                $customerName,
                $customerPhone,
                $status,
                $proposalPayload,
            ): Order {
                $order = Order::query()->create([
                    'business_id' => $business->id,
                    'conversation_id' => $input['conversation_id'] ?? null,
                    'created_by_user_id' => $input['user']?->id ?? null,
                    'customer_id' => $customer?->id,
                    'status' => $status->value,
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'customer_phone_secondary' => $this->nullableString($input['customer_phone_secondary'] ?? null),
                    'delivery_address' => $this->nullableString($input['delivery_address'] ?? null),
                    'postal_code' => $this->nullableString($input['postal_code'] ?? null),
                    'payment_method' => $this->nullableString($input['payment_method'] ?? null),
                    'subtotal' => $subtotal,
                    'delivery_fee_amount' => $deliveryFee,
                    'total' => $total,
                    'currency' => $business->currency ?: 'LKR',
                    'proposal_payload' => $proposalPayload,
                    'validation_errors' => null,
                    'idempotency_key' => $idempotencyKey,
                ]);

                foreach ($lines['items'] as $item) {
                    OrderItem::query()->create([
                        'order_id' => $order->id,
                        'product_id' => $item['product_id'],
                        'product_variant_id' => $item['product_variant_id'],
                        'product_name' => $item['product_name'],
                        'variant_name' => $item['variant_name'],
                        'sku' => $item['sku'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'is_negotiated' => (bool) ($item['is_negotiated'] ?? false),
                        'list_unit_price' => ($item['is_negotiated'] ?? false) ? ($item['list_unit_price'] ?? null) : null,
                        'line_total' => $item['line_total'],
                    ]);
                }

                return $order->load(['items', 'customer']);
            });

            $this->afterOrderPersisted($business, $persisted);

            return $persisted;
        } catch (UniqueConstraintViolationException $exception) {
            // Re-query outside the rolled-back transaction so Postgres aborted-tx
            // state cannot block the idempotent lookup after a concurrent insert.
            if ($idempotencyKey === null) {
                throw $exception;
            }

            $existing = Order::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->with(['items', 'customer'])
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertIdempotentReplayMatches($existing, $input, $status);

            return $existing;
        }
    }

    private function afterOrderPersisted(Business $business, Order $order): void
    {
        try {
            $this->attributions->linkOrder($business, $order);
        } catch (\Throwable) {
            // Attribution must not undo a persisted order.
        }

        if ($order->conversation_id === null) {
            return;
        }

        $conversation = Conversation::query()->find($order->conversation_id);
        if ($conversation !== null && (int) $conversation->business_id === (int) $business->id) {
            try {
                $this->followUps->cancelForOrder($conversation);
            } catch (\Throwable) {
                // Follow-up cancellation is best-effort after order persistence.
            }
        }
    }

    /**
     * Confirm-time sellability: products/variants must still belong and be active,
     * but line prices are never rewritten from the catalog.
     */
    private function assertSellableSnapshotsIntact(Business $business, Order $order): void
    {
        $order->loadMissing('items');

        if ($order->items->isEmpty()) {
            throw new OrderException('Orders without items cannot be confirmed.');
        }

        foreach ($order->items as $item) {
            $variant = ProductVariant::query()
                ->with('product')
                ->whereKey($item->product_variant_id)
                ->first();

            if ($variant === null || $variant->product === null) {
                throw new OrderException(
                    'Order line references a missing product variant and cannot be confirmed.'
                );
            }

            if ((int) $variant->product->business_id !== (int) $business->id) {
                throw new OrderException(
                    'Order line references a variant outside this business.'
                );
            }

            if (! $variant->product->is_active || ! $variant->is_available) {
                throw new OrderException(
                    'One or more products are no longer sellable and the order cannot be confirmed.'
                );
            }
        }
    }

    /**
     * Live stock check under row locks. Does not deduct or reserve stock.
     *
     * @throws OrderInsufficientStockException
     */
    private function assertStockAvailableForConfirm(
        Business $business,
        Order $order,
    ): void {
        $shortfalls = [];

        foreach ($order->items as $item) {
            /** @var ProductVariant $lockedVariant */
            $lockedVariant = ProductVariant::query()
                ->whereKey($item->product_variant_id)
                ->lockForUpdate()
                ->firstOrFail();

            $available = (int) $lockedVariant->stock_quantity;
            $ordered = (int) $item->quantity;

            if ($available < $ordered) {
                $shortfalls[] = [
                    'product_variant_id' => (int) $lockedVariant->id,
                    'sku' => $item->sku,
                    'ordered' => $ordered,
                    'available' => $available,
                ];
            }
        }

        if ($shortfalls === []) {
            return;
        }

        $lines = array_map(
            static fn (array $row): string => sprintf(
                'SKU %s ordered %d available %d',
                $row['sku'] ?: ('#'.$row['product_variant_id']),
                $row['ordered'],
                $row['available'],
            ),
            $shortfalls,
        );

        throw new OrderInsufficientStockException(
            'Insufficient stock to confirm this order: '.implode('; ', $lines).'.',
            $shortfalls,
        );
    }

    /**
     * Idempotent replay must reuse the same commercial order identity.
     *
     * Compared: status, conversation, customer link/snapshots, delivery /
     * payment fields, and line variant+quantity pairs.
     * Not compared: timestamps, created_by_user_id, proposal_payload blobs,
     * resolved money snapshots (catalog prices may change after create), or
     * other nondeterministic metadata.
     *
     * @param  array<string, mixed>  $input
     */
    private function assertIdempotentReplayMatches(
        Order $existing,
        array $input,
        OrderStatus $status,
    ): void {
        $existing->loadMissing('items');

        $sameStatus = $existing->status === $status;
        $sameConversation = (int) ($existing->conversation_id ?? 0) === (int) ($input['conversation_id'] ?? 0);
        $sameCustomerId = (int) ($existing->customer_id ?? 0) === (int) ($this->nullableInt($input['customer_id'] ?? null) ?? 0);

        $incomingCustomerId = $this->nullableInt($input['customer_id'] ?? null);
        if ($incomingCustomerId !== null) {
            // Linked customer: identity is the FK. Name/phone snapshots stay
            // historical and are not re-compared against live Customer rows.
            $sameCustomerName = true;
            $sameCustomerPhone = true;
        } else {
            $sameCustomerName = $this->nullableString($existing->customer_name)
                === $this->nullableString($input['customer_name'] ?? null);
            $sameCustomerPhone = $this->nullableString($existing->customer_phone)
                === $this->nullableString($input['customer_phone'] ?? null);
        }

        $sameSecondaryPhone = $this->nullableString($existing->customer_phone_secondary)
            === $this->nullableString($input['customer_phone_secondary'] ?? null);
        $sameAddress = $this->nullableString($existing->delivery_address)
            === $this->nullableString($input['delivery_address'] ?? null);
        $samePostal = $this->nullableString($existing->postal_code)
            === $this->nullableString($input['postal_code'] ?? null);
        $samePayment = $this->nullableString($existing->payment_method)
            === $this->nullableString($input['payment_method'] ?? null);
        $sameItems = $this->normalizeItemFingerprint($existing->items)
            === $this->normalizeItemFingerprint($input['items'] ?? []);

        if ($sameStatus
            && $sameConversation
            && $sameCustomerId
            && $sameCustomerName
            && $sameCustomerPhone
            && $sameSecondaryPhone
            && $sameAddress
            && $samePostal
            && $samePayment
            && $sameItems
        ) {
            return;
        }

        throw new OrderException(
            'Idempotency key was already used for a different order.'
        );
    }

    /**
     * @param  iterable<int, array<string, mixed>|OrderItem>  $items
     * @return list<array{product_variant_id: int, quantity: int}>
     */
    private function normalizeItemFingerprint(iterable $items): array
    {
        $normalized = [];

        foreach ($items as $item) {
            if ($item instanceof OrderItem) {
                $variantId = (int) $item->product_variant_id;
                $quantity = (int) $item->quantity;
            } elseif (is_array($item)) {
                $rawVariant = $item['product_variant_id'] ?? null;
                $rawQty = $item['quantity'] ?? null;

                if (! $this->isPositiveIntLike($rawVariant) || ! $this->isPositiveIntLike($rawQty)) {
                    // Unparseable lines cannot be treated as equivalent to a
                    // persisted commercial snapshot.
                    $normalized[] = [
                        'product_variant_id' => -1,
                        'quantity' => -1,
                    ];

                    continue;
                }

                $variantId = (int) $rawVariant;
                $quantity = (int) $rawQty;
            } else {
                $normalized[] = [
                    'product_variant_id' => -1,
                    'quantity' => -1,
                ];

                continue;
            }

            $normalized[] = [
                'product_variant_id' => $variantId,
                'quantity' => $quantity,
            ];
        }

        usort($normalized, static function (array $a, array $b): int {
            return [$a['product_variant_id'], $a['quantity']] <=> [$b['product_variant_id'], $b['quantity']];
        });

        return $normalized;
    }

    private function isPositiveIntLike(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return null;
    }

    private function resolveOptionalCustomer(Business $business, mixed $customerId): ?Customer
    {
        if ($customerId === null || $customerId === '') {
            return null;
        }

        if (! is_int($customerId) && ! (is_string($customerId) && ctype_digit((string) $customerId))) {
            throw new OrderException('Customer is invalid.');
        }

        $customer = Customer::query()->whereKey((int) $customerId)->first();

        if ($customer === null) {
            throw new OrderException('Customer not found.');
        }

        if ((int) $customer->business_id !== (int) $business->id) {
            throw new OrderException('Customer does not belong to this business.');
        }

        if (! $customer->is_active) {
            throw new OrderException('Inactive customers cannot be used on a new order.');
        }

        return $customer;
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
