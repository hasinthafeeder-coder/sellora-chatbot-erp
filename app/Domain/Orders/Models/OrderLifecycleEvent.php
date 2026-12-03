<?php

namespace App\Domain\Orders\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderLifecycleEvent extends Model
{
    protected $fillable = [
        'business_id',
        'order_id',
        'conversation_id',
        'staff_inbox_item_id',
        'event_type',
        'payload',
        'outbound_delivery_status',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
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

    public function staffInboxItem(): BelongsTo
    {
        return $this->belongsTo(StaffInboxItem::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
