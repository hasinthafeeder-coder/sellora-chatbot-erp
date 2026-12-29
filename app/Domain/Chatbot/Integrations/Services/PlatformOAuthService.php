<?php

namespace App\Domain\Chatbot\Integrations\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\Providers\InstagramAccountSelectionRequiredException;
use App\Domain\Chatbot\Integrations\Meta\Providers\MessengerPageSelectionRequiredException;
use App\Domain\Chatbot\Integrations\Meta\Providers\WhatsAppPhoneSelectionRequiredException;
use App\Domain\Chatbot\Integrations\Support\MessagingProviderRegistry;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

/**
 * Starts and completes provider OAuth using single-use tenant-bound state.
 */
class PlatformOAuthService
{
    public function __construct(
        private readonly MessagingProviderRegistry $providers,
        private readonly OAuthStateService $states,
    ) {}

    /**
     * @return array{authorization_url: string, state: string}
     */
    public function begin(Business $business, User $user, PlatformIdentifier $platform): array
    {
        $provider = $this->providers->get($platform);

        if (! $provider->isConfigured()) {
            throw new RuntimeException(
                $provider->label().' OAuth is not configured on this server. Complete Meta app prerequisites first.'
            );
        }

        $state = $this->states->issue(
            $business,
            $user,
            $platform,
            redirectPath: route('chatbot.platforms.setup', $platform->value, absolute: false),
        );

        $url = $provider->buildAuthorizationUrl($state->state);

        $this->assertAllowedOAuthHost($url);

        return [
            'authorization_url' => $url,
            'state' => $state->state,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function completeFromCallback(
        array $query,
        ?PlatformIdentifier $expectedPlatform = null,
        ?User $expectedUser = null,
        ?Business $expectedBusiness = null,
    ): PlatformConnection {
        $error = $query['error'] ?? null;
        if (is_string($error) && $error !== '') {
            $description = is_string($query['error_description'] ?? null)
                ? (string) $query['error_description']
                : $error;
            throw new InvalidArgumentException('Meta authorization was denied: '.$description);
        }

        $stateValue = isset($query['state']) ? (string) $query['state'] : '';
        $code = isset($query['code']) ? (string) $query['code'] : '';

        if ($stateValue === '' || $code === '') {
            throw new InvalidArgumentException('OAuth callback is missing state or authorization code.');
        }

        $platform = $expectedPlatform ?? $this->states->platformFor($stateValue);

        if ($expectedPlatform !== null && $platform !== $expectedPlatform) {
            throw new InvalidArgumentException('OAuth state platform mismatch.');
        }

        $state = $this->states->consume(
            $stateValue,
            $platform,
            expectedUserId: $expectedUser?->id,
            expectedBusinessId: $expectedBusiness?->id,
        );

        $business = Business::query()->whereKey($state->business_id)->first();
        $user = User::query()->whereKey($state->user_id)->first();

        if ($business === null || $user === null) {
            throw new InvalidArgumentException('OAuth state references an invalid tenant or user.');
        }

        $membershipOk = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->exists();

        if (! $membershipOk) {
            throw new InvalidArgumentException('OAuth state user is not an active member of the bound business.');
        }

        $provider = $this->providers->get($platform);

        try {
            return $provider->completeOAuth($business, $user, $code, $query);
        } catch (
            MessengerPageSelectionRequiredException|
            InstagramAccountSelectionRequiredException|
            WhatsAppPhoneSelectionRequiredException $e
        ) {
            // Bubble to controller for selection UI — OAuth code already exchanged; do not mark Connected.
            throw $e;
        }
    }

    private function assertAllowedOAuthHost(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST);
        $allowed = config('meta.allowed_oauth_hosts', []);

        if (! is_string($host) || $host === '' || ! is_array($allowed) || ! in_array($host, $allowed, true)) {
            throw new RuntimeException('OAuth authorization URL host is not allowed.');
        }
    }
}
