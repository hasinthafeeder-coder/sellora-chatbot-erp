<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ConnectionVerificationStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Contracts\MessagingPlatformProvider;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Integrations\Meta\Support\MetaFacebookLogin;
use App\Domain\Chatbot\Integrations\Services\PlatformOAuthPendingSelectionService;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

/**
 * Facebook Pages / Messenger OAuth + Page asset binding.
 *
 * Uses Facebook Login → /me/accounts → Page access token. Webhook Page
 * subscription remains a separately documented, approval-gated step.
 */
class MessengerProvider implements MessagingPlatformProvider
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PlatformConnectionService $connections,
        private readonly PlatformOAuthPendingSelectionService $pendingSelections,
    ) {}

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
        return MetaFacebookLogin::credentialsConfigured()
            && MetaFacebookLogin::oauthLiveEnabled()
            && (bool) config('meta.messenger_oauth_enabled', false);
    }

    public function prerequisites(): array
    {
        return [
            'Enable the Messenger product on the Sellora Meta Developer App and complete any required App Review for pages_messaging.',
            'Use a Facebook Page you admin. Personal profiles cannot be connected.',
            'Platform operators must set META_APP_ID, META_APP_SECRET, META_OAUTH_REDIRECT_URI, META_OAUTH_LIVE_ENABLED=true, and META_MESSENGER_OAUTH_ENABLED=true.',
            'Configure the Meta App webhook callback URL and Page messaging fields separately (not activated by OAuth alone).',
            'Connected means Page authorization + token validation succeeded. It does not mean webhooks or live messaging are fully ready.',
        ];
    }

    public function scopes(): array
    {
        return config('meta.messenger.scopes', []);
    }

    public function buildAuthorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Facebook Messenger OAuth is not enabled on this server.');
        }

        return MetaFacebookLogin::authorizationUrl($this->scopes(), $state);
    }

    public function completeOAuth(
        Business $business,
        User $actor,
        string $authorizationCode,
        array $callbackQuery = [],
    ): PlatformConnection {
        unset($callbackQuery);

        if (! $this->isConfigured()) {
            throw new RuntimeException('Facebook Messenger OAuth is not enabled on this server.');
        }

        $tokenPayload = $this->graph->exchangeAuthorizationCode(
            $authorizationCode,
            MetaFacebookLogin::redirectUri()
        );

        $userToken = (string) $tokenPayload['access_token'];
        $expiresIn = isset($tokenPayload['expires_in']) ? (int) $tokenPayload['expires_in'] : null;
        $metaUserId = $this->graph->currentAppScopedUserId($userToken);
        $pages = $this->discoverPages($userToken);

        if ($pages === []) {
            throw new InvalidArgumentException(
                'No Facebook Pages with messaging access were available for this authorization. Confirm you admin an eligible Page, then retry.'
            );
        }

        if (count($pages) === 1) {
            return $this->bindPage($business, $pages[0], $expiresIn, $this->scopes(), $metaUserId);
        }

        $pending = $this->pendingSelections->issue($business, $actor, $this->platform(), [
            'pages' => $pages,
            'expires_in' => $expiresIn,
            'scopes' => $this->scopes(),
            'meta_user_id' => $metaUserId,
        ]);

        throw new MessengerPageSelectionRequiredException($pending);
    }

    /**
     * Complete binding after the tenant selects a Page from a pending OAuth session.
     */
    public function completePageSelection(
        Business $business,
        User $actor,
        string $selectionToken,
        string $pageId,
    ): PlatformConnection {
        $pending = $this->pendingSelections->consume(
            $selectionToken,
            $business,
            $actor,
            $this->platform()
        );

        $page = $this->findPendingPage($pending, $pageId);

        $metaUserId = trim((string) ($pending->meta_user_id ?: data_get($pending->assets, 'meta_user_id', '')));

        return $this->bindPage(
            $business,
            $page,
            isset($pending->assets['expires_in']) ? (int) $pending->assets['expires_in'] : null,
            is_array($pending->assets['scopes'] ?? null) ? $pending->assets['scopes'] : $this->scopes(),
            $metaUserId !== '' ? $metaUserId : null,
        );
    }

    /**
     * @return list<array{id: string, name: string, category: ?string, access_token: string, tasks: list<string>}>
     */
    private function discoverPages(string $userToken): array
    {
        $response = $this->graph->get('me/accounts', $userToken, [
            'fields' => 'id,name,category,access_token,tasks',
            'limit' => 100,
        ]);

        $data = $response['data'] ?? [];
        if (! is_array($data)) {
            return [];
        }

        $pages = [];
        foreach ($data as $row) {
            if (! is_array($row) || blank($row['id'] ?? null) || blank($row['access_token'] ?? null)) {
                continue;
            }

            $pages[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? 'Untitled Page'),
                'category' => isset($row['category']) ? (string) $row['category'] : null,
                'access_token' => (string) $row['access_token'],
                'tasks' => array_values(array_filter(array_map('strval', is_array($row['tasks'] ?? null) ? $row['tasks'] : []))),
            ];
        }

        return $pages;
    }

    /**
     * @param  array{id: string, name: string, category: ?string, access_token: string, tasks?: list<string>}  $page
     * @param  list<string>  $scopes
     */
    private function bindPage(
        Business $business,
        array $page,
        ?int $expiresIn,
        array $scopes,
        ?string $metaUserId = null,
    ): PlatformConnection {
        $pageId = (string) $page['id'];

        // Validate Page token can read the Page before marking connected.
        $verified = $this->graph->get($pageId, (string) $page['access_token'], [
            'fields' => 'id,name',
        ]);

        if ((string) ($verified['id'] ?? '') !== $pageId) {
            throw new InvalidArgumentException('Selected Facebook Page could not be validated with the granted token.');
        }

        $this->connections->assertNoConflictingActiveAccount($business, $this->platform(), $pageId);

        return $this->connections->upsertActiveConnection($business, [
            'platform' => $this->platform(),
            'external_account_id' => $pageId,
            'meta_user_id' => $metaUserId,
            'display_name' => (string) ($verified['name'] ?? $page['name'] ?? 'Facebook Page'),
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'page_access_token' => (string) $page['access_token'],
                'access_token' => (string) $page['access_token'],
                'page_id' => $pageId,
                'connection_method' => 'oauth',
                'scopes' => $scopes,
            ],
            'token_expires_at' => $expiresIn ? now()->addSeconds($expiresIn) : null,
            'webhook_subscribed' => false,
            'last_checked_at' => now(),
            'last_verified_at' => now(),
            'verification_status' => ConnectionVerificationStatus::AssetsValidated->value,
            'last_error_category' => null,
            'outbound_enabled' => true,
            'granted_scopes' => $scopes,
            'provider_metadata' => [
                'connection_method' => 'oauth',
                'page_id' => $pageId,
                'page_category' => $page['category'] ?? null,
                'graph_version' => config('meta.graph_version'),
                'webhook_note' => 'Page webhook subscription is not completed by OAuth. Configure Meta App webhooks separately before claiming live Messenger delivery.',
                'messaging_ready' => false,
            ],
        ]);
    }

    /**
     * @return array{id: string, name: string, category: ?string, access_token: string, tasks?: list<string>}
     */
    private function findPendingPage(PlatformOAuthPendingSelection $pending, string $pageId): array
    {
        $pages = data_get($pending->assets, 'pages', []);
        if (! is_array($pages)) {
            throw new InvalidArgumentException('Pending Page list is empty. Restart authorization.');
        }

        foreach ($pages as $page) {
            if (is_array($page) && (string) ($page['id'] ?? '') === $pageId && filled($page['access_token'] ?? null)) {
                return [
                    'id' => (string) $page['id'],
                    'name' => (string) ($page['name'] ?? 'Untitled Page'),
                    'category' => isset($page['category']) ? (string) $page['category'] : null,
                    'access_token' => (string) $page['access_token'],
                    'tasks' => array_values(array_filter(array_map('strval', is_array($page['tasks'] ?? null) ? $page['tasks'] : []))),
                ];
            }
        }

        throw new InvalidArgumentException('Selected Page is not part of this authorization session.');
    }
}
