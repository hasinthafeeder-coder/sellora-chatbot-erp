<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingOutboundDispatcher;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * AI ↔ human handover and assignment workflow.
 *
 * Authorization of actor membership is enforced by callers/policies; this
 * service still verifies assignee membership and conversation ownership.
 */
class HumanHandoverService
{
    public function __construct(
        private readonly ConversationEventLogger $events,
        private readonly BusinessService $businesses,
        private readonly WhatsAppOutboundDispatcher $outbound,
        private readonly MetaPageMessagingOutboundDispatcher $pageOutbound,
        private readonly MissedWhilePausedAttention $missedWhilePaused,
    ) {}

    /**
     * Request human attention. Idempotent when already needing human / assigned.
     */
    public function requestHandover(
        Conversation $conversation,
        HandoverReason $reason,
        ?User $actor = null,
        ?string $note = null,
    ): Conversation {
        return DB::transaction(function () use ($conversation, $reason, $actor, $note): Conversation {
            /** @var Conversation $locked */
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [ConversationStatus::NeedsHuman, ConversationStatus::Assigned], true)) {
                // Preserve first reason; refresh timestamp only if still null.
                if ($locked->handed_over_at === null) {
                    $locked->handed_over_at = now();
                    $locked->save();
                }

                return $locked->refresh();
            }

            if ($locked->status === ConversationStatus::Resolved) {
                throw new InvalidArgumentException('Resolved conversations must be reopened before handover.');
            }

            $locked->status = ConversationStatus::NeedsHuman;
            $locked->needs_human = true;
            $locked->handover_reason = $reason;
            $locked->handed_over_at = $locked->handed_over_at ?? now();
            $locked->resolved_at = null;
            $locked->save();

            $cancelled = $this->cancelQueuedAutoReplies($locked);

            $this->events->record($locked, ConversationEventType::HandoverRequested, $actor, [
                'reason' => $reason->value,
                'note' => $note,
                'cancelled_queued_auto_replies' => $cancelled,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Claim/assign a conversation to a business member.
     */
    public function assign(
        Conversation $conversation,
        User $assignee,
        ?User $actor = null,
    ): Conversation {
        return DB::transaction(function () use ($conversation, $assignee, $actor): Conversation {
            /** @var Conversation $locked */
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $business = $this->requireBusiness($locked);

            if (! $this->businesses->userHasActiveMembership($assignee, $business)) {
                throw new InvalidArgumentException('Assignee must be an active member of this business.');
            }

            if ($locked->status === ConversationStatus::Resolved) {
                throw new InvalidArgumentException('Resolved conversations must be reopened before assignment.');
            }

            $wasAlreadyAssignedToSame = $locked->status === ConversationStatus::Assigned
                && (int) $locked->assigned_to_user_id === (int) $assignee->id;

            $locked->status = ConversationStatus::Assigned;
            $locked->needs_human = true;
            $locked->assigned_to_user_id = $assignee->id;
            $locked->assigned_at = now();
            $locked->handed_over_at = $locked->handed_over_at ?? now();
            $locked->handover_reason = $locked->handover_reason ?? HandoverReason::StaffTakeover;
            $locked->resolved_at = null;
            $locked->save();

            $this->cancelQueuedAutoReplies($locked);

            if (! $wasAlreadyAssignedToSame) {
                $this->events->record($locked, ConversationEventType::AgentAssigned, $actor ?? $assignee, [
                    'assigned_to_user_id' => $assignee->id,
                ]);
                $this->events->record($locked, ConversationEventType::HumanTakeoverStarted, $actor ?? $assignee, [
                    'assigned_to_user_id' => $assignee->id,
                ]);
            }

            return $locked->refresh();
        });
    }

    public function takeOver(Conversation $conversation, User $actor): Conversation
    {
        return $this->assign($conversation, $actor, $actor);
    }

    /**
     * Explicitly return the conversation to AI handling.
     */
    public function resumeAi(Conversation $conversation, User $actor): Conversation
    {
        return DB::transaction(function () use ($conversation, $actor): Conversation {
            /** @var Conversation $locked */
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ConversationStatus::AiHandling) {
                // Paused-bot chats stay on AI handling. Returning them to AI is
                // how staff acknowledge the messages that arrived while paused.
                $this->missedWhilePaused->clear($locked);

                return $locked->refresh();
            }

            $locked->status = ConversationStatus::AiHandling;
            $locked->needs_human = false;
            $locked->assigned_to_user_id = null;
            $locked->assigned_at = null;
            $locked->handover_reason = null;
            $locked->resolved_at = null;
            $locked->missed_while_paused_at = null;
            $locked->save();

            $this->events->record($locked, ConversationEventType::AiResumed, $actor);

            return $locked->refresh();
        });
    }

    public function resolve(Conversation $conversation, User $actor): Conversation
    {
        return DB::transaction(function () use ($conversation, $actor): Conversation {
            /** @var Conversation $locked */
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ConversationStatus::Resolved) {
                return $locked;
            }

            $locked->status = ConversationStatus::Resolved;
            $locked->needs_human = false;
            $locked->resolved_at = now();
            $locked->missed_while_paused_at = null;
            $locked->save();

            $cancelled = $this->cancelQueuedAutoReplies($locked);

            $this->events->record($locked, ConversationEventType::ConversationResolved, $actor, [
                'cancelled_queued_auto_replies' => $cancelled,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Reopen a resolved conversation into needs_human (explicit human queue).
     */
    public function reopen(Conversation $conversation, User $actor): Conversation
    {
        return DB::transaction(function () use ($conversation, $actor): Conversation {
            /** @var Conversation $locked */
            $locked = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ConversationStatus::Resolved) {
                throw new InvalidArgumentException('Only resolved conversations can be reopened.');
            }

            $locked->status = ConversationStatus::NeedsHuman;
            $locked->needs_human = true;
            $locked->resolved_at = null;
            $locked->handed_over_at = $locked->handed_over_at ?? now();
            $locked->handover_reason = $locked->handover_reason ?? HandoverReason::StaffTakeover;
            $locked->save();

            $this->events->record($locked, ConversationEventType::ConversationReopened, $actor);

            return $locked->refresh();
        });
    }

    private function cancelQueuedAutoReplies(Conversation $conversation): int
    {
        return $this->outbound->cancelQueuedAutoReplies($conversation)
            + $this->pageOutbound->cancelQueuedAutoReplies($conversation);
    }

    private function requireBusiness(Conversation $conversation): Business
    {
        $business = $conversation->business;

        if ($business === null && $conversation->business_id !== null) {
            $business = Business::query()->whereKey($conversation->business_id)->first();
        }

        if ($business === null) {
            throw new RuntimeException('Conversation is missing business ownership.');
        }

        return $business;
    }
}
