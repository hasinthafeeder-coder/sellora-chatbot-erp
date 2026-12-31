<?php

namespace App\Domain\Orders\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Models\OrderReturnReceipt;
use App\Domain\Fulfilment\Enums\OrderFulfilmentState;
use App\Domain\Fulfilment\Models\FulfilmentBatch;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Support\Money;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Models\OrderPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Order extends Model
{
    protected $fillable = [
        'business_id',
        'conversation_id',
        'created_by_user_id',
        'customer_id',
        'status',
        'confirmed_at',
        'confirmed_by_user_id',
        'customer_name',
        'customer_phone',
        'customer_phone_secondary',
        'delivery_address',
        'postal_code',
        'payment_method',
        'subtotal',
        'delivery_fee_amount',
        'total',
        'currency',
        'proposal_payload',
        'validation_errors',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'confirmed_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'delivery_fee_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'proposal_payload' => 'array',
            'validation_errors' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function confirmedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function fulfilmentBatches(): HasMany
    {
        return $this->hasMany(FulfilmentBatch::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function deliveryOutcomes(): HasMany
    {
        return $this->hasMany(OrderDeliveryOutcome::class);
    }

    public function quantityResolutions(): HasMany
    {
        return $this->hasMany(OrderQuantityResolution::class);
    }

    public function returnReceipts(): HasMany
    {
        return $this->hasMany(OrderReturnReceipt::class);
    }

    public function totalResolvedUnfulfilledQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => (int) $item->resolved_unfulfilled_quantity);
    }

    public function totalFulfillableQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => $item->fulfillableQuantity());
    }

    public function totalDeliveredQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => (int) $item->delivered_quantity);
    }

    public function totalAwaitingDeliveryOutcomeQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => $item->awaitingDeliveryOutcomeQuantity());
    }

    /**
     * Every line is delivered, failed or resolved as never issued, and at least
     * one unit was delivered.
     */
    public function isDeliveryComplete(): bool
    {
        $this->loadMissing('items');

        return $this->items->isNotEmpty()
            && $this->items->every(fn (OrderItem $item): bool => $item->hasTerminalDeliveryOutcome())
            && $this->totalDeliveredQuantity() > 0;
    }

    /**
     * Payment dimension (denormalised, maintained by OrderPaymentService).
     * Independent of `orders.status`.
     */
    public function paymentState(): OrderPaymentState
    {
        return OrderPaymentState::fromStored($this->getAttribute('payment_status'));
    }

    public function totalOrderedQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => (int) $item->quantity);
    }

    public function totalFulfilledQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => (int) $item->fulfilled_quantity);
    }

    public function outstandingQuantity(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum(fn (OrderItem $item): int => $item->outstandingQuantity());
    }

    public function isPartiallyFulfilled(): bool
    {
        return $this->totalFulfilledQuantity() > 0 && $this->outstandingQuantity() > 0;
    }

    public function isFullyFulfilled(): bool
    {
        $this->loadMissing('items');

        return $this->items->isNotEmpty() && $this->outstandingQuantity() === 0;
    }

    /**
     * Fulfilment dimension, independent of `orders.status`.
     */
    public function fulfilmentState(): OrderFulfilmentState
    {
        if ($this->isFullyFulfilled()) {
            return OrderFulfilmentState::Completed;
        }

        return $this->isPartiallyFulfilled()
            ? OrderFulfilmentState::Partial
            : OrderFulfilmentState::None;
    }

    /**
     * SQL equivalent of {@see isFullyFulfilled()}: has lines and none outstanding.
     */
    public function scopeFullyFulfilled(Builder $query): Builder
    {
        return $query
            ->whereHas('items')
            ->whereDoesntHave('items', function (Builder $items): void {
                $items->whereColumn('order_items.fulfilled_quantity', '<', 'order_items.quantity');
            });
    }

    /**
     * SQL equivalent of {@see isPartiallyFulfilled()}: some quantity fulfilled, some outstanding.
     */
    public function scopePartiallyFulfilled(Builder $query): Builder
    {
        return $query
            ->whereHas('items', function (Builder $items): void {
                $items->where('order_items.fulfilled_quantity', '>', 0);
            })
            ->whereHas('items', function (Builder $items): void {
                $items->whereColumn('order_items.fulfilled_quantity', '<', 'order_items.quantity');
            });
    }

    /**
     * SQL equivalent of {@see fulfilmentState()} === None (nothing fulfilled yet).
     */
    public function scopeNothingFulfilled(Builder $query): Builder
    {
        return $query->whereDoesntHave('items', function (Builder $items): void {
            $items->where('order_items.fulfilled_quantity', '>', 0);
        });
    }

    /**
     * Completed sale for this release (Task 32 Decision 10 / Phase E):
     * order status `confirmed` AND fulfilment state completed. Confirmation alone
     * is never a completed sale. Payment state is a separate dimension.
     */
    public function scopeCompletedSales(Builder $query): Builder
    {
        return $query
            ->where('orders.status', OrderStatus::Confirmed->value)
            ->fullyFulfilled();
    }

    /**
     * Chatbot / conversation proposal path (presentation only).
     */
    public function isChatbotProposal(): bool
    {
        return $this->conversation_id !== null || $this->proposal_payload !== null;
    }

    public function hasSnapshottedDeliveryFee(): bool
    {
        return $this->delivery_fee_amount !== null && $this->delivery_fee_amount !== '';
    }

    /**
     * Snapshotted delivery fee, falling back to legacy proposal payload presentation.
     */
    public function presentationDeliveryFee(): ?string
    {
        if ($this->hasSnapshottedDeliveryFee()) {
            try {
                return Money::of($this->delivery_fee_amount, 'Delivery fee');
            } catch (InvalidArgumentException) {
                return null;
            }
        }

        $payload = $this->proposal_payload;
        if (! is_array($payload)) {
            return null;
        }

        foreach (['delivery_fee', 'delivery_fee_amount', 'delivery_fee_total'] as $key) {
            if (! array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
                continue;
            }

            try {
                return Money::of($payload[$key], 'Delivery fee');
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return null;
    }
}
