<?php

namespace App\Domain\FollowUps\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Enums\FollowUpStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationFollowUp extends Model
{
    protected $fillable = [
        'business_id',
        'conversation_id',
        'sequence',
        'status',
        'scheduled_at',
        'sent_at',
        'cancelled_at',
        'cancel_reason',
        'sent_message_id',
        'idempotency_key',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'status' => FollowUpStatus::class,
            'sequence' => 'integer',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    public function sentMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'sent_message_id');
    }
}
