<?php

namespace App\Domain\Attribution\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderAttribution extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'conversation_attribution_id',
        'link_quality',
        'linked_at',
    ];

    protected function casts(): array
    {
        return [
            'linked_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function conversationAttribution(): BelongsTo
    {
        return $this->belongsTo(ConversationAttribution::class);
    }
}
