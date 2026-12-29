<?php

namespace App\Domain\Delivery\Models;

use App\Domain\Orders\Models\OrderItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderDeliveryOutcomeLine extends Model
{
    protected $fillable = [
        'order_delivery_outcome_id',
        'order_item_id',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    public function outcome(): BelongsTo
    {
        return $this->belongsTo(OrderDeliveryOutcome::class, 'order_delivery_outcome_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
