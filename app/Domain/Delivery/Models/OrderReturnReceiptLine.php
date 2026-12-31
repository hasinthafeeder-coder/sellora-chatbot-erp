<?php

namespace App\Domain\Delivery\Models;

use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Orders\Models\OrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderReturnReceiptLine extends Model
{
    protected $fillable = [
        'order_return_receipt_id',
        'order_item_id',
        'received_quantity',
        'sellable_quantity',
        'stock_movement_id',
    ];

    protected function casts(): array
    {
        return [
            'received_quantity' => 'integer',
            'sellable_quantity' => 'integer',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(OrderReturnReceipt::class, 'order_return_receipt_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
