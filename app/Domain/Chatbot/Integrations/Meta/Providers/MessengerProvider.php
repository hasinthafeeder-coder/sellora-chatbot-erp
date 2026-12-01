<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Contracts\MessagingPlatformProvider;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Models\User;
use RuntimeException;

/**
 * Facebook Pages / Messenger provider boundary.
 *
 * Inbound/outbound text adapters exist under Meta\PageMessaging when a
 * platform_connections row is present. OAuth Page asset selection UI remains
 * stubbed — live binding still requires Meta Page permissions + credentials.
 */
class MessengerProvider implements MessagingPlatformProvider
{
    public function platform(): PlatformIdentifier
    {
        return PlatformIdentifier::FacebookMessenger;
    }

    public function label(): string
    {
        return PlatformIdentifier::FacebookMessenger->label();
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function prerequisites(): array
    {
        return [
            'Configure WhatsApp Cloud API first to validate Meta app + webhook plumbing.',
            'Enable Messenger product and a Facebook Page with pages_messaging.',
            'Page selection OAuth completion is reserved for the next integration pass.',
        ];
    }

    public function scopes(): array
    {
        return config('meta.messenger.scopes', []);
    }

    public function buildAuthorizationUrl(string $state): string
    {
        unset($state);
        throw new RuntimeException('Facebook Messenger OAuth is not enabled yet.');
    }

    public function completeOAuth(
        Business $business,
        User $actor,
        string $authorizationCode,
        array $callbackQuery = [],
    ): PlatformConnection {
        unset($business, $actor, $authorizationCode, $callbackQuery);
        throw new RuntimeException('Facebook Messenger OAuth is not enabled yet.');
    }
}
