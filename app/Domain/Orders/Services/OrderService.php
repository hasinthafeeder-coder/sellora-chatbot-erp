<?php

namespace App\Domain\Orders\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Data\OrderProposalValidationResult;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Support\Money;
use App\Domain\Orders\Support\OrderLineResolver;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Business-scoped sales order foundation.
 *
 * Controllers and AI must not persist orders or invent prices/totals.
 * Draft / proposed creation does not mutate inventory.
 * Confirmation validates/freezes an order and does not deduct stock; stock is
 * deducted at fulfilment issue (SELLORA_SALES_LIFECYCLE_DECISIONS_V1 LD-2/LD-6).
 * Task 32 implementation remains blocked until its specification is released.
 */
class OrderService
{
    public function __construct(
        private readonly OrderLineResolver $lines,
        private readonly OrderProposalValidator $proposals,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Order>
     */
    public function paginateForBusiness(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        return Order::query()
            ->where('business_id', $business->id)
            ->with(['customer'])
            ->withCount('items')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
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
     * confirmed sale — Task 32 confirmation / fulfilment issue remain blocked.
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
     * @param  array{
     *     items: list<array{product_variant_id: int|string, quantity: int|string}>,
     *     customer_id?: int|string|null,
     *     customer_name?: ?string,
     *     customer_phone?: ?string,
     *     delivery_address?: ?string,
     *     payment_method?: ?string,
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
                ->first();

            if ($existing !== null) {
                return $existing->load(['items', 'customer']);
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

        try {
            return DB::transaction(function () use (
                $business,
                $input,
                $lines,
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
                    'subtotal' => $lines['subtotal'],
                    'total' => $lines['total'],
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
                        'line_total' => $item['line_total'],
                    ]);
                }

                return $order->load(['items', 'customer']);
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey === null) {
                throw $exception;
            }

            $existing = Order::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            return $existing->load(['items', 'customer']);
        }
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
