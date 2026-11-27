<?php

namespace App\Domain\Chatbot\Integrations\Support;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Contracts\MessagingPlatformProvider;
use App\Domain\Chatbot\Integrations\Meta\Providers\InstagramMessagingProvider;
use App\Domain\Chatbot\Integrations\Meta\Providers\MessengerProvider;
use App\Domain\Chatbot\Integrations\Meta\Providers\WhatsAppCloudProvider;
use InvalidArgumentException;

/**
 * Resolves provider implementations for official messaging platforms.
 */
final class MessagingProviderRegistry
{
    public function __construct(
        private readonly WhatsAppCloudProvider $whatsApp,
        private readonly MessengerProvider $messenger,
        private readonly InstagramMessagingProvider $instagram,
    ) {}

    public function get(PlatformIdentifier|string $platform): MessagingPlatformProvider
    {
        $id = $platform instanceof PlatformIdentifier
            ? $platform
            : PlatformIdentifier::tryFrom((string) $platform);

        if ($id === null) {
            throw new InvalidArgumentException('Unknown messaging platform.');
        }

        return match ($id) {
            PlatformIdentifier::WhatsappBusiness => $this->whatsApp,
            PlatformIdentifier::FacebookMessenger => $this->messenger,
            PlatformIdentifier::Instagram => $this->instagram,
        };
    }

    /**
     * @return list<MessagingPlatformProvider>
     */
    public function all(): array
    {
        return [
            $this->whatsApp,
            $this->messenger,
            $this->instagram,
        ];
    }
}
