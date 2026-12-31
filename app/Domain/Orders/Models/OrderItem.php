<?php

namespace App\Domain\Orders\Models;

use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'variant_name',
        'sku',
        'quantity',
        'fulfilled_quantity',
        'delivered_quantity',
        'failed_delivery_quantity',
        'resolved_unfulfilled_quantity',
        'returned_quantity',
        'sellable_returned_quantity',
        'unit_price',
        'is_negotiated',
        'list_unit_price',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'fulfilled_quantity' => 'integer',
            'delivered_quantity' => 'integer',
            'failed_delivery_quantity' => 'integer',
            'resolved_unfulfilled_quantity' => 'integer',
            'returned_quantity' => 'integer',
            'sellable_returned_quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'is_negotiated' => 'boolean',
            'list_unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    /**
     * Ordered minus cumulatively fulfilled (never negative).
     */
    public function outstandingQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->fulfilled_quantity);
    }

    /**
     * Never-issued quantity that may still be fulfilled or resolved (LD-5).
     * Resolved units stay "outstanding" for the fulfilment dimension and the
     * completed-sales view; they only stop further issue and count as
     * delivery-terminal.
     */
    public function fulfillableQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->fulfilled_quantity - (int) $this->resolved_unfulfilled_quantity);
    }

    /**
     * Issued (fulfilled) quantity with no delivery outcome yet.
     */
    public function awaitingDeliveryOutcomeQuantity(): int
    {
        return max(0, (int) $this->fulfilled_quantity - (int) $this->delivered_quantity - (int) $this->failed_delivery_quantity);
    }

    /**
     * Failed units that have not yet been physically received back.
     */
    public function returnableFailedQuantity(): int
    {
        return max(0, (int) $this->failed_delivery_quantity - (int) $this->returned_quantity);
    }

    /**
     * Every ordered unit is delivered, failed, or resolved as never issued.
     */
    public function hasTerminalDeliveryOutcome(): bool
    {
        return (int) $this->quantity > 0
            && (int) $this->delivered_quantity + (int) $this->failed_delivery_quantity + (int) $this->resolved_unfulfilled_quantity === (int) $this->quantity;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }
}
