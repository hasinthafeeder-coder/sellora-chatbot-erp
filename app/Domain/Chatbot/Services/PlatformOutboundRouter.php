<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingOutboundDispatcher;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Models\Message;

/**
 * Routes customer-visible outbound dispatch to the channel transport.
 */
class PlatformOutboundRouter
{
    public function __construct(
        private readonly WhatsAppOutboundDispatcher $whatsApp,
        private readonly MetaPageMessagingOutboundDispatcher $pageMessaging,
    ) {}

    public function queueIfApplicable(Message $message, bool $async = true): Message
    {
        $message->loadMissing('conversation');
        $channel = $message->conversation?->channel;

        return match ($channel) {
            PlatformIdentifier::WhatsappBusiness->value => $this->whatsApp->queueIfApplicable($message, $async),
            PlatformIdentifier::FacebookMessenger->value,
            PlatformIdentifier::Instagram->value => $this->pageMessaging->queueIfApplicable($message, $async),
            default => $this->markLocalOnly($message, 'No external messaging transport for this channel.'),
        };
    }

    private function markLocalOnly(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::LocalOnly;
        $message->delivery_error = $reason;
        $message->save();

        return $message->refresh();
    }
}
