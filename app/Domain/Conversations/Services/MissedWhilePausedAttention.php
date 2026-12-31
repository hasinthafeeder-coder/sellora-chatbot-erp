<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * T7b: a customer message that arrives while the chatbot is paused or has never
 * been activated is saved but not answered. The conversation keeps its status,
 * so the bot can answer again once it is resumed, and gets a separate marker so
 * staff can see that someone is waiting.
 *
 * The marker stores the time of the first unanswered message. It is cleared when
 * staff reply, resolve the conversation or return it to AI, or when the bot
 * answers a later message. Chats already with staff (needs human or assigned)
 * are skipped: they are already in the attention queue.
 *
 * Every write is scoped to the conversation's own business_id.
 */
class MissedWhilePausedAttention
{
    public function markIfChatbotInactive(Conversation $conversation): void
    {
        $businessId = (int) $conversation->business_id;
        if ($businessId <= 0 || $conversation->isInternalStaffChannel()) {
            return;
        }

        if ($this->chatbotIsActive($businessId)) {
            return;
        }

        DB::transaction(function () use ($conversation, $businessId): void {
            /** @var Conversation|null $locked */
            $locked = Conversation::query()
                ->whereKey($conversation->id)
                ->where('business_id', $businessId)
                ->lockForUpdate()
                ->first();

            if ($locked === null || $locked->missed_while_paused_at !== null) {
                return;
            }

            if (in_array($locked->status, [ConversationStatus::NeedsHuman, ConversationStatus::Assigned], true)) {
                return;
            }

            $locked->missed_while_paused_at = now();
            $locked->save();
        });
    }

    /**
     * Clear the marker after the conversation was answered or closed by a person
     * or by the bot. The caller must already have loaded the conversation for
     * its own tenant.
     */
    public function clear(Conversation $conversation): void
    {
        $businessId = (int) $conversation->business_id;
        if ($businessId <= 0) {
            return;
        }

        Conversation::query()
            ->whereKey($conversation->id)
            ->where('business_id', $businessId)
            ->whereNotNull('missed_while_paused_at')
            ->update([
                'missed_while_paused_at' => null,
                'updated_at' => now(),
            ]);

        $conversation->missed_while_paused_at = null;
    }

    /**
     * Paused or never activated. A deactivated business is not part of this
     * marker; T3 already keeps its bot silent.
     */
    private function chatbotIsActive(int $businessId): bool
    {
        return ChatbotSetting::query()
            ->where('business_id', $businessId)
            ->where('status', ChatbotStatus::Active->value)
            ->exists();
    }
}
