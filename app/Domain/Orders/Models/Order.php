<?php

namespace App\Domain\Orders\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Support\Money;
use App\Models\User;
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
        'customer_name',
        'customer_phone',
        'customer_phone_secondary',
        'delivery_address',
        'postal_code',
        'payment_method',
        'subtotal',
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
            'subtotal' => 'decimal:2',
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

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Chatbot / conversation proposal path (presentation only).
     *
     * Persisted status remains `proposed` or `draft`; this does not imply
     * confirmation (LD-1 / Task 32).
     */
    public function isChatbotProposal(): bool
    {
        return $this->conversation_id !== null || $this->proposal_payload !== null;
    }

    /**
     * Optional delivery-fee figure from proposal payload when present.
     *
     * Delivery fees are not allocated into order totals until Task 32 money
     * allocation is specified (LD-11). Returns null when unavailable.
     */
    public function presentationDeliveryFee(): ?string
    {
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
