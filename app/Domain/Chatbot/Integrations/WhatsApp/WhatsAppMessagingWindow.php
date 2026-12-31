<?php

namespace App\Domain\Chatbot\Integrations\WhatsApp;

use App\Domain\Conversations\Models\Conversation;
use Carbon\CarbonInterface;

/**
 * WhatsApp customer service window (free-form / service messages).
 *
 * Official rule: a 24-hour window opens/resets when the customer messages
 * (or calls) the business. Outside the window only approved templates may be sent.
 *
 * @see https://developers.facebook.com/docs/whatsapp/cloud-api/guides/send-messages
 */
class WhatsAppMessagingWindow
{
    public function hours(): int
    {
        $configured = (int) config('meta.whatsapp.customer_service_window_hours', 24);

        // Meta's customer service window is 24 hours. Config may shorten it for tests,
        // but must never lengthen it past the provider window.
        return min(24, max(1, $configured));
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

    public function expiresAt(Conversation $conversation): ?CarbonInterface
    {
        if ($conversation->last_customer_inbound_at === null) {
            return null;
        }

        return $conversation->last_customer_inbound_at->copy()->addHours($this->hours());
    }

    public function configuredFallbackTemplateName(): ?string
    {
        $name = trim((string) config('meta.whatsapp.fallback_template_name', ''));

        return $name !== '' ? $name : null;
    }

    public function configuredFallbackTemplateLanguage(): string
    {
        $lang = trim((string) config('meta.whatsapp.fallback_template_language', 'en'));

        return $lang !== '' ? $lang : 'en';
    }
}
