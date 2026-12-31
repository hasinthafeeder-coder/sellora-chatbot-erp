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
use Throwable;

/**
 * Official WhatsApp Business Platform (Cloud API) connection provider.
 *
 * Uses Facebook Login for Business / OAuth code exchange, then discovers
 * WABA + phone number assets via Graph API. When multiple phones are eligible,
 * the tenant must explicitly select one — never silently bind the first.
 * Embedded Signup v4 is handled by WhatsAppEmbeddedSignupService when enabled.
 */
class WhatsAppCloudProvider implements MessagingPlatformProvider
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PlatformConnectionService $connections,
        private readonly PlatformOAuthPendingSelectionService $pendingSelections,
    ) {}

    public function platform(): PlatformIdentifier
    {
        return PlatformIdentifier::WhatsappBusiness;
    }

    public function label(): string
    {
        return PlatformIdentifier::WhatsappBusiness->label();
    }

    public function isConfigured(): bool
    {
        return MetaFacebookLogin::credentialsConfigured()
            && MetaFacebookLogin::oauthLiveEnabled();
    }

    public function prerequisites(): array
    {
        return [
            'Create a Meta app with the WhatsApp product / Cloud API, or use an existing WhatsApp Business Account.',
            'In Meta Developer → WhatsApp → API Setup (or WhatsApp Manager), copy the Phone Number ID and WhatsApp Business Account ID (WABA ID).',
            'Generate a System User or temporary access token that can message with that phone number. Paste it into Sellora — never share Meta App Secret with tenants.',
            'Platform operators configure META_APP_SECRET and META_WEBHOOK_VERIFY_TOKEN server-side for webhook signature verification (not entered by tenants).',
            'Subscribe the Sellora webhook callback URL in the Meta App Dashboard so inbound messages reach this business.',
            'Optional OAuth: META_APP_ID / META_APP_SECRET / META_OAUTH_REDIRECT_URI plus META_OAUTH_LIVE_ENABLED=true. Manual connection does not require OAuth or Embedded Signup.',
            'Embedded Signup (Tech Provider): META_APP_ID / META_APP_SECRET / META_WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID plus META_WHATSAPP_EMBEDDED_SIGNUP_ENABLED=true. The setup page domain must be HTTPS and listed in the Meta app allowed domains.',
            'After Embedded Signup, the business customer must add a payment method in WhatsApp Manager. Sellora does not share a Solution Partner credit line.',
            'A business may connect multiple distinct phone number IDs. The same phone number cannot be claimed by another business while active.',
        ];
    }

    public function scopes(): array
    {
        return config('meta.whatsapp.scopes', []);
    }

    public function buildAuthorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('WhatsApp Cloud API OAuth is not configured on this server.');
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
            throw new RuntimeException('WhatsApp Cloud API OAuth is not configured on this server.');
        }

        $tokenPayload = $this->graph->exchangeAuthorizationCode(
            $authorizationCode,
            MetaFacebookLogin::redirectUri()
        );

        $accessToken = (string) $tokenPayload['access_token'];
        $expiresIn = isset($tokenPayload['expires_in']) ? (int) $tokenPayload['expires_in'] : null;
        $metaUserId = $this->graph->currentAppScopedUserId($accessToken);

        $shared = $this->graph->get('me/businesses', $accessToken, [
            'fields' => 'id,name,owned_whatsapp_business_accounts{id,name,phone_numbers{id,display_phone_number,verified_name}}',
        ]);

        $phones = $this->discoverPhoneAssets($shared['data'] ?? []);

        if ($phones === []) {
            throw new InvalidArgumentException(
                'No WhatsApp Business phone number assets were available for this Meta authorization. Complete WABA / phone setup in Meta, then retry. Embedded Signup is not implemented in Sellora.'
            );
        }

        if (count($phones) === 1) {
            return $this->bindPhone(
                $business,
                $phones[0],
                $accessToken,
                $expiresIn,
                $tokenPayload['token_type'] ?? 'bearer',
                $metaUserId,
            );
        }

        $pending = $this->pendingSelections->issue($business, $actor, $this->platform(), [
            'phones' => $phones,
            'access_token' => $accessToken,
            'token_type' => $tokenPayload['token_type'] ?? 'bearer',
            'expires_in' => $expiresIn,
            'scopes' => $this->scopes(),
            'meta_user_id' => $metaUserId,
        ]);

        throw new WhatsAppPhoneSelectionRequiredException($pending);
    }

    /**
     * Complete binding after the tenant selects a phone from a pending OAuth session.
     */
    public function completePhoneSelection(
        Business $business,
        User $actor,
        string $selectionToken,
        string $phoneNumberId,
    ): PlatformConnection {
        $pending = $this->pendingSelections->consume(
            $selectionToken,
            $business,
            $actor,
            $this->platform()
        );

        $phone = $this->findPendingPhone($pending, $phoneNumberId);
        $accessToken = trim((string) data_get($pending->assets, 'access_token', ''));
        if ($accessToken === '') {
            throw new InvalidArgumentException('Pending WhatsApp authorization token is missing. Restart authorization.');
        }

        $metaUserId = trim((string) ($pending->meta_user_id ?: data_get($pending->assets, 'meta_user_id', '')));

        return $this->bindPhone(
            $business,
            $phone,
            $accessToken,
            isset($pending->assets['expires_in']) ? (int) $pending->assets['expires_in'] : null,
            (string) ($pending->assets['token_type'] ?? 'bearer'),
            $metaUserId !== '' ? $metaUserId : null,
        );
    }

    /**
     * @param  list<mixed>  $businesses
     * @return list<array{waba_id: string, waba_name: ?string, phone_number_id: string, phone_number: ?string, display_name: string}>
     */
    private function discoverPhoneAssets(array $businesses): array
    {
        $phones = [];

        foreach ($businesses as $businessNode) {
            if (! is_array($businessNode)) {
                continue;
            }

            $wabas = data_get($businessNode, 'owned_whatsapp_business_accounts.data', []);
            if (! is_array($wabas)) {
                continue;
            }

            foreach ($wabas as $waba) {
                if (! is_array($waba) || blank($waba['id'] ?? null)) {
                    continue;
                }

                $phoneRows = data_get($waba, 'phone_numbers.data', []);
                if (! is_array($phoneRows)) {
                    continue;
                }

                foreach ($phoneRows as $phone) {
                    if (! is_array($phone) || blank($phone['id'] ?? null)) {
                        continue;
                    }

                    $display = (string) ($phone['verified_name'] ?? $phone['display_phone_number'] ?? 'WhatsApp number');

                    $phones[] = [
                        'waba_id' => (string) $waba['id'],
                        'waba_name' => isset($waba['name']) ? (string) $waba['name'] : null,
                        'phone_number_id' => (string) $phone['id'],
                        'phone_number' => isset($phone['display_phone_number']) ? (string) $phone['display_phone_number'] : null,
                        'display_name' => $display,
                    ];
                }
            }
        }

        return $phones;
    }

    /**
     * @param  array{waba_id: string, waba_name: ?string, phone_number_id: string, phone_number: ?string, display_name: string}  $asset
     */
    private function bindPhone(
        Business $business,
        array $asset,
        string $accessToken,
        ?int $expiresIn,
        string $tokenType,
        ?string $metaUserId = null,
    ): PlatformConnection {
        $phoneNumberId = (string) $asset['phone_number_id'];

        $this->connections->assertNoConflictingActiveAccount(
            $business,
            $this->platform(),
            $phoneNumberId
        );

        $credentials = [
            'access_token' => $accessToken,
            'token_type' => $tokenType,
            'waba_id' => $asset['waba_id'],
            'phone_number_id' => $phoneNumberId,
            'connection_method' => 'oauth',
            'scopes' => $this->scopes(),
        ];

        $webhookSubscribed = false;
        try {
            $this->graph->post($asset['waba_id'].'/subscribed_apps', $accessToken);
            $webhookSubscribed = true;
        } catch (Throwable) {
            // Connection can still be saved; webhook subscription may be completed later in Meta UI.
            $webhookSubscribed = false;
        }

        return $this->connections->upsertActiveConnection($business, [
            'platform' => $this->platform(),
            'external_account_id' => $phoneNumberId,
            'meta_user_id' => $metaUserId,
            'display_name' => $asset['display_name'],
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => $credentials,
            'token_expires_at' => $expiresIn ? now()->addSeconds($expiresIn) : null,
            'webhook_subscribed' => $webhookSubscribed,
            'last_checked_at' => now(),
            'last_verified_at' => now(),
            'verification_status' => ConnectionVerificationStatus::AssetsValidated->value,
            'last_error_category' => null,
            'outbound_enabled' => true,
            'granted_scopes' => $this->scopes(),
            'provider_metadata' => [
                'connection_method' => 'oauth',
                'waba_id' => $asset['waba_id'],
                'waba_name' => $asset['waba_name'],
                'phone_number' => $asset['phone_number'],
                'graph_version' => config('meta.graph_version'),
            ],
        ]);
    }

    /**
     * @return array{waba_id: string, waba_name: ?string, phone_number_id: string, phone_number: ?string, display_name: string}
     */
    private function findPendingPhone(PlatformOAuthPendingSelection $pending, string $phoneNumberId): array
    {
        $phones = data_get($pending->assets, 'phones', []);
        if (! is_array($phones)) {
            throw new InvalidArgumentException('Pending WhatsApp phone list is empty. Restart authorization.');
        }

        foreach ($phones as $phone) {
            if (is_array($phone) && (string) ($phone['phone_number_id'] ?? '') === $phoneNumberId) {
                return [
                    'waba_id' => (string) $phone['waba_id'],
                    'waba_name' => isset($phone['waba_name']) ? (string) $phone['waba_name'] : null,
                    'phone_number_id' => (string) $phone['phone_number_id'],
                    'phone_number' => isset($phone['phone_number']) ? (string) $phone['phone_number'] : null,
                    'display_name' => (string) ($phone['display_name'] ?? 'WhatsApp number'),
                ];
            }
        }

        throw new InvalidArgumentException('Selected WhatsApp phone number was not part of this authorization session.');
    }
}
