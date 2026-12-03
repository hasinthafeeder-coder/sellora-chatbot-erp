<?php

namespace App\Domain\StaffInbox\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use App\Domain\StaffInbox\Enums\StaffInboxItemStatus;
use App\Domain\StaffInbox\Enums\StaffInboxItemType;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffInboxItem extends Model
{
    protected $fillable = [
        'business_id',
        'type',
        'subject_type',
        'subject_id',
        'reason',
        'status',
        'conversation_id',
        'order_id',
        'assigned_to_user_id',
        'created_by_user_id',
        'resolved_by_user_id',
        'summary',
        'context',
        'outbound_delivery_status',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => StaffInboxItemType::class,
            'status' => StaffInboxItemStatus::class,
            'context' => 'array',
            'resolved_at' => 'datetime',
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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
