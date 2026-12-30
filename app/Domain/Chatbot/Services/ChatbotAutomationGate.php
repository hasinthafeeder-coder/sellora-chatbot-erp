<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Models\Message;

/**
 * Single answer to "may this business send automatic messages right now?".
 *
 * The business itself must be active and its chatbot explicitly Active: Paused,
 * never-activated (no chatbot_settings row) and deactivated tenants all mean
 * silence. Manual staff replies do not use this.
 *
 * Deliberately not memoized. Callers re-check inside one job after slow AI or
 * provider calls, so every call must see the current database value.
 */
class ChatbotAutomationGate
{
    public const CANCEL_REASON = 'Automatic reply cancelled — the chatbot is paused or not activated, or the business is deactivated.';

    public function allowsAutomaticMessages(int $businessId): bool
    {
        if ($businessId <= 0) {
            return false;
        }

        return Business::query()->whereKey($businessId)->where('is_active', true)->exists()
            && ChatbotSetting::query()
                ->where('business_id', $businessId)
                ->where('status', ChatbotStatus::Active->value)
                ->exists();
    }

    /**
     * Call when automation is switched off. Without this, switching it back on before
     * the queue drains would send replies queued before the switch-off.
     */
    public function cancelQueuedAutomaticMessages(int $businessId): int
    {
        return Message::query()
            ->whereHas('conversation', fn ($query) => $query->where('business_id', $businessId))
            ->where('auto_reply', true)
            ->where('delivery_status', MessageDeliveryStatus::Queued->value)
            ->whereNull('provider_message_id')
            ->update([
                'delivery_status' => MessageDeliveryStatus::Cancelled->value,
                'delivery_error' => self::CANCEL_REASON,
            ]);
    }
}
