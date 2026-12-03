<?php

namespace App\Domain\Fulfilment\Models;

use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FulfilmentBatchLine extends Model
{
    protected $fillable = [
        'fulfilment_batch_id',
        'order_item_id',
        'product_variant_id',
        'quantity',
        'stock_movement_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(FulfilmentBatch::class, 'fulfilment_batch_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
