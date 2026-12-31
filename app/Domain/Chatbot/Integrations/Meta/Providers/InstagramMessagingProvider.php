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
use App\Domain\Chatbot\Services\PageWebhookSubscriptionService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

/**
 * Instagram Professional messaging via Page-linked Instagram Business accounts.
 *
 * Official path used here: Facebook Login → Pages with linked IG professional
 * account → store IG business account id (matches webhook entry.id) + Page token.
 * Instagram Login (non-Page) is a different product path and is not claimed here.
 */
class InstagramMessagingProvider implements MessagingPlatformProvider
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PlatformConnectionService $connections,
        private readonly PlatformOAuthPendingSelectionService $pendingSelections,
        private readonly PageWebhookSubscriptionService $pageSubscriptions,
    ) {}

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
        return MetaFacebookLogin::credentialsConfigured()
            && MetaFacebookLogin::oauthLiveEnabled()
            && (bool) config('meta.instagram_oauth_enabled', false);
    }

    public function prerequisites(): array
    {
        return [
            'Convert the Instagram account to Professional (Business or Creator) and link it to a Facebook Page you admin.',
            'Enable Instagram Messaging permissions on the Sellora Meta App. App Review is typically required for Live mode.',
            'Platform operators must set META_APP_ID, META_APP_SECRET, META_OAUTH_REDIRECT_URI, META_OAUTH_LIVE_ENABLED=true, and META_INSTAGRAM_OAUTH_ENABLED=true.',
            'Subscribe Instagram messaging webhook fields on the Meta App Dashboard. Sellora installs the app on the linked Facebook Page.',
            'Account linking success does not mean live Instagram messaging is fully operational until webhooks arrive.',
        ];
    }

    public function scopes(): array
    {
        $scopes = config('meta.instagram.scopes', []);
        if ((bool) config('meta.lead_ads.oauth_scopes_enabled', false)) {
            $scopes = array_values(array_unique(array_merge(
                is_array($scopes) ? $scopes : [],
                config('meta.lead_ads.scopes', []),
            )));
        }

        return $scopes;
    }

    public function buildAuthorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Instagram Messaging OAuth is not enabled on this server.');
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
            throw new RuntimeException('Instagram Messaging OAuth is not enabled on this server.');
        }

        $tokenPayload = $this->graph->exchangeAuthorizationCode(
            $authorizationCode,
            MetaFacebookLogin::redirectUri()
        );

        $userToken = (string) $this->graph->exchangeLongLivedUserToken((string) $tokenPayload['access_token'])['access_token'];
        $metaUserId = $this->graph->currentAppScopedUserId($userToken);
        $pages = $this->discoverEligiblePages($userToken);

        if ($pages === []) {
            throw new InvalidArgumentException(
                'No Page-linked Instagram Professional accounts were available. Link an Instagram Professional account to a Facebook Page you admin, then retry.'
            );
        }

        if (count($pages) === 1) {
            return $this->bindInstagram($business, $pages[0], $this->scopes(), $metaUserId);
        }

        $pending = $this->pendingSelections->issue($business, $actor, $this->platform(), [
            'pages' => $pages,
            'scopes' => $this->scopes(),
            'meta_user_id' => $metaUserId,
        ]);

        throw new InstagramAccountSelectionRequiredException($pending);
    }

    public function completeAccountSelection(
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

        return $this->bindInstagram(
            $business,
            $page,
            is_array($pending->assets['scopes'] ?? null) ? $pending->assets['scopes'] : $this->scopes(),
            $metaUserId !== '' ? $metaUserId : null,
        );
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     category: ?string,
     *     access_token: string,
     *     instagram_id: string,
     *     instagram_username: ?string
     * }>
     */
    private function discoverEligiblePages(string $userToken): array
    {
        $response = $this->graph->get('me/accounts', $userToken, [
            'fields' => 'id,name,category,access_token,instagram_business_account{id,username,name}',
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

            $igId = data_get($row, 'instagram_business_account.id');
            if (blank($igId)) {
                continue;
            }

            $pages[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? 'Untitled Page'),
                'category' => isset($row['category']) ? (string) $row['category'] : null,
                'access_token' => (string) $row['access_token'],
                'instagram_id' => (string) $igId,
                'instagram_username' => data_get($row, 'instagram_business_account.username')
                    ? (string) data_get($row, 'instagram_business_account.username')
                    : null,
            ];
        }

        return $pages;
    }

    /**
     * @param  array{
     *     id: string,
     *     name: string,
     *     category: ?string,
     *     access_token: string,
     *     instagram_id: string,
     *     instagram_username: ?string
     * }  $page
     * @param  list<string>  $scopes
     */
    private function bindInstagram(
        Business $business,
        array $page,
        array $scopes,
        ?string $metaUserId = null,
    ): PlatformConnection {
        $igId = (string) $page['instagram_id'];
        $pageToken = (string) $page['access_token'];

        $verified = $this->graph->get($igId, $pageToken, [
            'fields' => 'id,username,name',
        ]);

        if ((string) ($verified['id'] ?? '') !== $igId) {
            throw new InvalidArgumentException('Selected Instagram account could not be validated with the granted token.');
        }

        $this->connections->assertNoConflictingActiveAccount($business, $this->platform(), $igId);

        $username = (string) ($verified['username'] ?? $page['instagram_username'] ?? 'Instagram');

        $connection = $this->connections->upsertActiveConnection($business, [
            'platform' => $this->platform(),
            'external_account_id' => $igId,
            'meta_user_id' => $metaUserId,
            'display_name' => '@'.$username,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'page_access_token' => $pageToken,
                'access_token' => $pageToken,
                'page_id' => (string) $page['id'],
                'instagram_business_account_id' => $igId,
                'connection_method' => 'oauth_page_linked',
                'scopes' => $scopes,
            ],
            'token_expires_at' => null,
            'webhook_subscribed' => false,
            'last_checked_at' => now(),
            'last_verified_at' => now(),
            'verification_status' => ConnectionVerificationStatus::AssetsValidated->value,
            'last_error_category' => null,
            'outbound_enabled' => true,
            'granted_scopes' => $scopes,
            'provider_metadata' => [
                'connection_method' => 'oauth_page_linked',
                'page_id' => (string) $page['id'],
                'page_name' => $page['name'],
                'instagram_business_account_id' => $igId,
                'instagram_username' => $username,
                'graph_version' => config('meta.graph_version'),
                'messaging_ready' => false,
                'api_path' => 'page_linked_instagram_messaging',
            ],
        ]);

        $subscription = $this->pageSubscriptions->subscribe($connection);
        $metadata = is_array($connection->provider_metadata) ? $connection->provider_metadata : [];
        $metadata['webhook_note'] = $subscription['subscribed']
            ? 'The linked Page installed this app. Instagram webhook fields must also be subscribed on the Meta App Dashboard.'
            : ($subscription['note'] ?? 'Page webhook subscription did not complete.');
        $metadata['messaging_ready'] = $subscription['subscribed'];

        $connection->forceFill([
            'webhook_subscribed' => $subscription['subscribed'],
            'provider_metadata' => $metadata,
        ])->save();

        return $connection->refresh();
    }

    /**
     * @return array{
     *     id: string,
     *     name: string,
     *     category: ?string,
     *     access_token: string,
     *     instagram_id: string,
     *     instagram_username: ?string
     * }
     */
    private function findPendingPage(PlatformOAuthPendingSelection $pending, string $pageId): array
    {
        $pages = data_get($pending->assets, 'pages', []);
        if (! is_array($pages)) {
            throw new InvalidArgumentException('Pending Instagram account list is empty. Restart authorization.');
        }

        foreach ($pages as $page) {
            if (
                is_array($page)
                && (string) ($page['id'] ?? '') === $pageId
                && filled($page['access_token'] ?? null)
                && filled($page['instagram_id'] ?? null)
            ) {
                return [
                    'id' => (string) $page['id'],
                    'name' => (string) ($page['name'] ?? 'Untitled Page'),
                    'category' => isset($page['category']) ? (string) $page['category'] : null,
                    'access_token' => (string) $page['access_token'],
                    'instagram_id' => (string) $page['instagram_id'],
                    'instagram_username' => isset($page['instagram_username']) ? (string) $page['instagram_username'] : null,
                ];
            }
        }

        throw new InvalidArgumentException('Selected Instagram-linked Page is not part of this authorization session.');
    }
}
