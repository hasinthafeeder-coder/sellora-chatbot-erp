<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Services\PlatformOutboundRouter;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Human agent replies and internal notes.
 *
 * Customer-visible human replies use the channel outbound router when a real
 * messaging transport is linked. Internal notes are never dispatched.
 */
class ConversationAgentService
{
    public function __construct(
        private readonly ConversationEventLogger $events,
        private readonly PlatformOutboundRouter $outbound,
        private readonly MissedWhilePausedAttention $missedWhilePaused,
    ) {}

    public function addHumanReply(Conversation $conversation, User $actor, string $content): Message
    {
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('Reply content is required.');
        }

        $message = DB::transaction(function () use ($conversation, $actor, $content): Message {
            $message = $conversation->messages()->create([
                'role' => 'human',
                'visibility' => MessageVisibility::Customer,
                'content' => $content,
                'auto_reply' => false,
                'metadata' => [
                    'actor_user_id' => $actor->id,
                    'channel' => $conversation->channel,
                ],
            ]);

            $this->touchLastMessage($conversation);

            return $message->refresh();
        });

        $dispatched = $this->outbound->queueIfApplicable($message->fresh());

        // A reply that failed to send does not answer the customer. Local-only
        // replies (no transport on this conversation) still count as answered.
        if (! $dispatched->delivery_status?->isTerminalFailure()) {
            $this->missedWhilePaused->clear($conversation);
        }

        $this->events->record($conversation, ConversationEventType::HumanReplyAdded, $actor, [
            'message_id' => $dispatched->id,
            'delivery' => $dispatched->delivery_status?->value,
        ]);

        return $dispatched;
    }

    public function addInternalNote(Conversation $conversation, User $actor, string $content): Message
    {
        $content = trim($content);
        if ($content === '') {
            throw new InvalidArgumentException('Note content is required.');
        }

        return DB::transaction(function () use ($conversation, $actor, $content): Message {
            $message = $conversation->messages()->create([
                'role' => 'system',
                'visibility' => MessageVisibility::Internal,
                'content' => $content,
                'metadata' => [
                    'actor_user_id' => $actor->id,
                    'internal_note' => true,
                ],
            ]);

            $this->events->record($conversation, ConversationEventType::InternalNoteAdded, $actor, [
                'message_id' => $message->id,
            ]);

            return $message->refresh();
        });
    }

    public function whatsappTransportReady(Conversation $conversation): bool
    {
        return $conversation->channel === PlatformIdentifier::WhatsappBusiness->value
            && $this->externalTransportReady($conversation);
    }

    public function externalTransportReady(Conversation $conversation): bool
    {
        if (! in_array($conversation->channel, [
            PlatformIdentifier::WhatsappBusiness->value,
            PlatformIdentifier::FacebookMessenger->value,
            PlatformIdentifier::Instagram->value,
        ], true)) {
            return false;
        }

        $conversation->loadMissing('platformConnection');

        return $conversation->platformConnection !== null
            && $conversation->platformConnection->allowsOutboundDispatch();
    }

    private function touchLastMessage(Conversation $conversation): void
    {
        $conversation->forceFill([
            'last_message_at' => now(),
        ])->save();
    }
}
