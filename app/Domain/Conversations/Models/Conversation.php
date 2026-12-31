<?php

namespace App\Domain\Conversations\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conversation extends Model
{
    protected $fillable = [
        'business_id',
        'channel',
        'external_id',
        'customer_name',
        'customer_phone',
        'language',
        'status',
        'needs_human',
        'handed_over_at',
        'assigned_to_user_id',
        'assigned_at',
        'handover_reason',
        'last_message_at',
        'last_customer_inbound_at',
        'follow_up_eligible_at',
        'follow_up_opt_out',
        'resolved_at',
        'platform_connection_id',
        'missed_while_paused_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'needs_human' => 'boolean',
            'handed_over_at' => 'datetime',
            'assigned_at' => 'datetime',
            'handover_reason' => HandoverReason::class,
            'last_message_at' => 'datetime',
            'last_customer_inbound_at' => 'datetime',
            'follow_up_eligible_at' => 'datetime',
            'follow_up_opt_out' => 'boolean',
            'resolved_at' => 'datetime',
            'missed_while_paused_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function customerVisibleMessages(): HasMany
    {
        return $this->hasMany(Message::class)
            ->where('visibility', MessageVisibility::Customer->value);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ConversationEvent::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function platformConnection(): BelongsTo
    {
        return $this->belongsTo(PlatformConnection::class);
    }

    public function allowsAutomaticAiReplies(): bool
    {
        $status = $this->status instanceof ConversationStatus
            ? $this->status
            : ConversationStatus::tryFrom((string) $this->status);

        return $status?->allowsAutomaticAiReplies() ?? false;
    }

    public function isInternalStaffChannel(): bool
    {
        return $this->channel === 'web' && $this->platform_connection_id === null;
    }
}
