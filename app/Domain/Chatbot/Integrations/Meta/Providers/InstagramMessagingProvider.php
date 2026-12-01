<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Contracts\MessagingPlatformProvider;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Models\User;
use RuntimeException;

/**
 * Instagram Messaging provider boundary (Page-linked or Instagram Login).
 *
 * Inbound/outbound text adapters exist under Meta\PageMessaging when a
 * platform_connections row is present. OAuth asset binding UI remains stubbed.
 */
class InstagramMessagingProvider implements MessagingPlatformProvider
{
    public function platform(): PlatformIdentifier
    {
        return PlatformIdentifier::Instagram;
    }

    public function label(): string
    {
        return PlatformIdentifier::Instagram->label();
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function prerequisites(): array
    {
        return [
            'Decide Page-linked Instagram Messaging vs Instagram Login flow (they differ).',
            'Do not reuse WhatsApp scopes; request Instagram messaging permissions only.',
            'OAuth asset binding for Instagram is reserved for a later pass.',
        ];
    }

    public function scopes(): array
    {
        return config('meta.instagram.scopes', []);
    }

    public function buildAuthorizationUrl(string $state): string
    {
        unset($state);
        throw new RuntimeException('Instagram Messaging OAuth is not enabled yet.');
    }

    public function completeOAuth(
        Business $business,
        User $actor,
        string $authorizationCode,
        array $callbackQuery = [],
    ): PlatformConnection {
        unset($business, $actor, $authorizationCode, $callbackQuery);
        throw new RuntimeException('Instagram Messaging OAuth is not enabled yet.');
    }
}
