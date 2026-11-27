<?php

namespace App\Http\Resources\Chat;

use App\Domain\Conversations\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'channel' => $this->channel,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'language' => $this->language,
            'needs_human' => $this->needs_human,
            'assigned_to_user_id' => $this->assigned_to_user_id,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
