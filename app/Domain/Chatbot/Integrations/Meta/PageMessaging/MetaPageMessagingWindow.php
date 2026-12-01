<?php

namespace App\Domain\Chatbot\Integrations\Meta\PageMessaging;

use App\Domain\Conversations\Models\Conversation;
use Carbon\CarbonInterface;

/**
 * Standard messaging window for Messenger / Instagram Page Messaging responses.
 *
 * Free-form RESPONSE messages require an open customer-service window (typically
 * 24 hours from the last customer inbound). Outside the window Sellora does not
 * invent tagged/message-tag marketing sends.
 */
class MetaPageMessagingWindow
{
    public function hours(): int
    {
        return max(1, (int) config('meta.page_messaging.customer_service_window_hours', 24));
    }

    public function isOpen(Conversation $conversation, ?CarbonInterface $now = null): bool
    {
        $openedAt = $conversation->last_customer_inbound_at;

        if ($openedAt === null) {
            return false;
        }

        $now ??= now();

        return $openedAt->copy()->addHours($this->hours())->greaterThan($now);
    }
}
