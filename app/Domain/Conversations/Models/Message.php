<?php

namespace App\Domain\Conversations\Models;

use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    protected $fillable = [
        'conversation_id',
        'role',
        'visibility',
        'content',
        'metadata',
        'delivery_status',
        'provider_message_id',
        'dispatch_attempted_at',
        'provider_accepted_at',
        'delivered_at',
        'read_at',
        'failed_at',
        'delivery_error',
        'auto_reply',
    ];

    protected function casts(): array
    {
        return [
            'visibility' => MessageVisibility::class,
            'delivery_status' => MessageDeliveryStatus::class,
            'metadata' => 'array',
            'dispatch_attempted_at' => 'datetime',
            'provider_accepted_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
            'auto_reply' => 'boolean',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function isInternal(): bool
    {
        return $this->visibility === MessageVisibility::Internal;
    }

    public function isCustomerVisible(): bool
    {
        return $this->visibility === MessageVisibility::Customer;
    }

    public function deliveryLabel(): ?string
    {
        return $this->delivery_status?->label();
    }
}
