<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Contracts\MessagingPlatformProvider;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;

/**
 * Official WhatsApp Business Platform (Cloud API) connection provider.
 *
 * Uses Facebook Login for Business / OAuth code exchange, then discovers
 * WABA + phone number assets via Graph API. Does not invent connected status
 * when credentials or assets are missing.
 */
class WhatsAppCloudProvider implements MessagingPlatformProvider
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PlatformConnectionService $connections,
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
        return filled(config('meta.app_id'))
            && filled(config('meta.app_secret'))
            && filled($this->redirectUri());
    }

    public function prerequisites(): array
    {
        return [
            'Create a Meta app with the WhatsApp product / Cloud API, or use an existing WhatsApp Business Account.',
            'In Meta Developer → WhatsApp → API Setup (or WhatsApp Manager), copy the Phone Number ID and WhatsApp Business Account ID (WABA ID).',
            'Generate a System User or temporary access token that can message with that phone number. Paste it into Sellora — never share Meta App Secret with tenants.',
            'Platform operators configure META_APP_SECRET and META_WEBHOOK_VERIFY_TOKEN server-side for webhook signature verification (not entered by tenants).',
            'Subscribe the Sellora webhook callback URL in the Meta App Dashboard so inbound messages reach this business.',
            'Optional: when META_APP_ID / META_APP_SECRET / META_OAUTH_REDIRECT_URI are set, OAuth authorization is also available. Manual connection does not require Embedded Signup.',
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

        $version = (string) config('meta.graph_version', 'v21.0');
        $query = http_build_query([
            'client_id' => config('meta.app_id'),
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
            'response_type' => 'code',
            'scope' => implode(',', $this->scopes()),
        ], '', '&', PHP_QUERY_RFC3986);

        return "https://www.facebook.com/{$version}/dialog/oauth?{$query}";
    }

    public function completeOAuth(
        Business $business,
        User $actor,
        string $authorizationCode,
        array $callbackQuery = [],
    ): PlatformConnection {
        unset($actor, $callbackQuery);

        if (! $this->isConfigured()) {
            throw new RuntimeException('WhatsApp Cloud API OAuth is not configured on this server.');
        }

        $tokenPayload = $this->graph->exchangeAuthorizationCode(
            $authorizationCode,
            $this->redirectUri()
        );

        $accessToken = (string) $tokenPayload['access_token'];
        $expiresIn = isset($tokenPayload['expires_in']) ? (int) $tokenPayload['expires_in'] : null;

        $shared = $this->graph->get('me/businesses', $accessToken, [
            'fields' => 'id,name,owned_whatsapp_business_accounts{id,name,phone_numbers{id,display_phone_number,verified_name}}',
        ]);

        $asset = $this->selectFirstPhoneAsset($shared['data'] ?? []);

        if ($asset === null) {
            throw new InvalidArgumentException(
                'No WhatsApp Business phone number assets were available for this Meta authorization. Complete Embedded Signup / WABA setup in Meta, then retry.'
            );
        }

        $credentials = [
            'access_token' => $accessToken,
            'token_type' => $tokenPayload['token_type'] ?? 'bearer',
            'waba_id' => $asset['waba_id'],
            'phone_number_id' => $asset['phone_number_id'],
            'scopes' => $this->scopes(),
        ];

        $webhookSubscribed = false;
        try {
            $this->graph->post($asset['waba_id'].'/subscribed_apps', $accessToken);
            $webhookSubscribed = true;
        } catch (RuntimeException) {
            // Connection can still be saved; webhook subscription may be completed later in Meta UI.
            $webhookSubscribed = false;
        }

        return $this->connections->upsertActiveConnection($business, [
            'platform' => $this->platform(),
            'external_account_id' => $asset['phone_number_id'],
            'display_name' => $asset['display_name'],
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => $credentials,
            'token_expires_at' => $expiresIn ? now()->addSeconds($expiresIn) : null,
            'webhook_subscribed' => $webhookSubscribed,
            'last_checked_at' => now(),
            'outbound_enabled' => true,
            'provider_metadata' => [
                'waba_id' => $asset['waba_id'],
                'waba_name' => $asset['waba_name'],
                'phone_number' => $asset['phone_number'],
                'graph_version' => config('meta.graph_version'),
            ],
        ]);
    }

    private function redirectUri(): string
    {
        $configured = config('meta.oauth_redirect_uri');

        if (filled($configured)) {
            return (string) $configured;
        }

        return route('integrations.meta.oauth.callback', [], absolute: true);
    }

    /**
     * @param  list<mixed>  $businesses
     * @return array{waba_id: string, waba_name: ?string, phone_number_id: string, phone_number: ?string, display_name: string}|null
     */
    private function selectFirstPhoneAsset(array $businesses): ?array
    {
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

                $phones = data_get($waba, 'phone_numbers.data', []);
                if (! is_array($phones)) {
                    continue;
                }

                foreach ($phones as $phone) {
                    if (! is_array($phone) || blank($phone['id'] ?? null)) {
                        continue;
                    }

                    $display = (string) ($phone['verified_name'] ?? $phone['display_phone_number'] ?? 'WhatsApp number');

                    return [
                        'waba_id' => (string) $waba['id'],
                        'waba_name' => isset($waba['name']) ? (string) $waba['name'] : null,
                        'phone_number_id' => (string) $phone['id'],
                        'phone_number' => isset($phone['display_phone_number']) ? (string) $phone['display_phone_number'] : null,
                        'display_name' => $display,
                    ];
                }
            }
        }

        return null;
    }
}
