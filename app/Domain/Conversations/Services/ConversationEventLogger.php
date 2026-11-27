<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationEvent;
use App\Models\User;

class ConversationEventLogger
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(
        Conversation $conversation,
        ConversationEventType $type,
        ?User $actor = null,
        array $payload = [],
    ): ConversationEvent {
        return ConversationEvent::query()->create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'event_type' => $type,
            'actor_user_id' => $actor?->id,
            'payload' => $payload === [] ? null : $payload,
            'created_at' => now(),
        ]);
    }
}
