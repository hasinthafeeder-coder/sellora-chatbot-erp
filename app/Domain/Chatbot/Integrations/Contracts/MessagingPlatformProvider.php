<?php

namespace App\Domain\Chatbot\Integrations\Contracts;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Models\User;

/**
 * Provider-specific OAuth + asset binding for official messaging platforms.
 */
interface MessagingPlatformProvider
{
    public function platform(): PlatformIdentifier;

    public function label(): string;

    /**
     * True only when server credentials required for this provider are configured.
     */
    public function isConfigured(): bool;

    /**
     * @return list<string>
     */
    public function prerequisites(): array;

    /**
     * @return list<string>
     */
    public function scopes(): array;

    public function buildAuthorizationUrl(string $state): string;

    /**
     * Exchange an authorization code and persist/update a tenant connection.
     *
     * @param  array<string, mixed>  $callbackQuery
     */
    public function completeOAuth(
        Business $business,
        User $actor,
        string $authorizationCode,
        array $callbackQuery = [],
    ): PlatformConnection;
}
