<?php

namespace App\Domain\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderQuantityResolutionLine extends Model
{
    protected $fillable = [
        'order_quantity_resolution_id',
        'order_item_id',
        'quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    public function resolution(): BelongsTo
    {
        return $this->belongsTo(OrderQuantityResolution::class, 'order_quantity_resolution_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
