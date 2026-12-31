<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ConnectionVerificationStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphException;
use App\Domain\Chatbot\Integrations\Meta\Support\MetaFacebookLogin;
use App\Domain\Chatbot\Models\PlatformConnection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * WhatsApp Embedded Signup v4 onboarding for a Tech Provider.
 *
 * Exchanges the Meta code server-side, verifies WABA + phone with Graph,
 * stores the business token encrypted, subscribes webhooks, and registers
 * the phone for Cloud API. Coexistence skips phone registration.
 *
 * Never logs or returns access tokens, PINs, or the Meta app secret.
 *
 * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider
 * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users
 */
class WhatsAppEmbeddedSignupService
{
    public const METHOD = 'embedded_signup';

    public const EVENT_FINISH = 'FINISH';

    public const EVENT_COEXISTENCE = 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING';

    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PlatformConnectionService $connections,
    ) {}

    public function isReady(): bool
    {
        return MetaFacebookLogin::embeddedSignupReady();
    }

    /**
     * @param  array{
     *     code: string,
     *     waba_id: string,
     *     phone_number_id: string,
     *     event: string
     * }  $input
     */
    public function complete(Business $business, array $input): PlatformConnection
    {
        if (! $this->isReady()) {
            throw new RuntimeException('WhatsApp Embedded Signup is not configured on this server.');
        }

        $code = trim((string) ($input['code'] ?? ''));
        $wabaId = trim((string) ($input['waba_id'] ?? ''));
        $phoneNumberId = trim((string) ($input['phone_number_id'] ?? ''));
        $event = trim((string) ($input['event'] ?? ''));

        if ($code === '' || $wabaId === '' || $phoneNumberId === '') {
            throw new InvalidArgumentException(
                'Embedded Signup must return an authorization code, WABA ID, and Phone Number ID.'
            );
        }

        if (! ctype_digit($wabaId) || ! ctype_digit($phoneNumberId)) {
            throw new InvalidArgumentException(
                'WABA ID and Phone Number ID must be numeric Meta identifiers.'
            );
        }

        if (! in_array($event, [self::EVENT_FINISH, self::EVENT_COEXISTENCE], true)) {
            throw new InvalidArgumentException(
                'Embedded Signup did not finish successfully. Complete the Meta flow and try again.'
            );
        }

        try {
            $tokenPayload = $this->graph->exchangeEmbeddedSignupCode($code);
        } catch (MetaGraphException $e) {
            throw new InvalidArgumentException($this->mapExchangeFailure($e));
        }

        $accessToken = trim((string) ($tokenPayload['access_token'] ?? ''));
        if ($accessToken === '') {
            throw new InvalidArgumentException('Meta did not return a business token for this signup.');
        }

        $verified = $this->verifyAssetAccess($wabaId, $phoneNumberId, $accessToken);

        $this->connections->assertNoConflictingActiveAccount(
            $business,
            PlatformIdentifier::WhatsappBusiness,
            $phoneNumberId
        );

        $webhookSubscribed = false;
        $webhookNote = null;
        try {
            $this->graph->post($wabaId.'/subscribed_apps', $accessToken);
            $webhookSubscribed = true;
        } catch (MetaGraphException $e) {
            $webhookNote = $this->safeMessage(
                'Webhook app subscription failed: '.$e->getMessage()
                .' Confirm the callback URL in Meta Developer tools, then retry or subscribe the app manually.'
            );
        } catch (Throwable) {
            $webhookNote = 'Webhook app subscription failed due to an unexpected error. Subscribe the WhatsApp app manually in Meta if inbound messages do not arrive.';
        }

        $coexistence = $event === self::EVENT_COEXISTENCE;
        $pin = $this->pinFor($business, $phoneNumberId);
        $phoneRegistered = $coexistence;
        $registerNote = $coexistence
            ? 'WhatsApp Business app coexistence skips Cloud API phone registration.'
            : null;

        if (! $coexistence) {
            [$phoneRegistered, $registerNote] = $this->registerPhone($phoneNumberId, $accessToken, $pin);
        }

        $credentials = [
            'access_token' => $accessToken,
            'token_type' => (string) ($tokenPayload['token_type'] ?? 'bearer'),
            'waba_id' => $wabaId,
            'phone_number_id' => $phoneNumberId,
            'connection_method' => self::METHOD,
            'two_step_pin' => $coexistence ? null : $pin,
        ];

        return $this->connections->upsertActiveConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => $phoneNumberId,
            'display_name' => $verified['display_name'],
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => $credentials,
            'token_expires_at' => isset($tokenPayload['expires_in'])
                ? now()->addSeconds((int) $tokenPayload['expires_in'])
                : null,
            'webhook_subscribed' => $webhookSubscribed,
            'last_checked_at' => now(),
            'last_verified_at' => now(),
            'verification_status' => ConnectionVerificationStatus::AssetsValidated->value,
            'last_error_category' => null,
            'outbound_enabled' => true,
            'granted_scopes' => config('meta.whatsapp.scopes', []),
            'provider_metadata' => [
                'connection_method' => self::METHOD,
                'waba_id' => $wabaId,
                'waba_name' => $verified['waba_name'],
                'phone_number' => $verified['phone_number'],
                'graph_version' => config('meta.graph_version'),
                'embedded_signup_event' => $event,
                'coexistence' => $coexistence,
                'phone_registered' => $phoneRegistered,
                'webhook_subscription_note' => $webhookNote,
                'phone_registration_note' => $registerNote,
            ],
        ]);
    }

    /**
     * Best-effort WABA webhook unsubscribe. Local disconnect still proceeds if Meta rejects it.
     *
     * @return array{attempted: bool, unsubscribed: bool, note: ?string}
     */
    public function unsubscribeWebhooks(PlatformConnection $connection, Business $business): array
    {
        if ((int) $connection->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Platform connection does not belong to this business.');
        }

        if ($connection->platform !== PlatformIdentifier::WhatsappBusiness) {
            return ['attempted' => false, 'unsubscribed' => false, 'note' => null];
        }

        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $token = trim((string) ($credentials['access_token'] ?? ''));
        $wabaId = trim((string) ($credentials['waba_id'] ?? data_get($connection->provider_metadata, 'waba_id', '')));

        if ($token === '' || $wabaId === '' || ! ctype_digit($wabaId)) {
            return ['attempted' => false, 'unsubscribed' => false, 'note' => null];
        }

        try {
            $this->graph->delete($wabaId.'/subscribed_apps', $token);

            return ['attempted' => true, 'unsubscribed' => true, 'note' => null];
        } catch (MetaGraphException $e) {
            return [
                'attempted' => true,
                'unsubscribed' => false,
                'note' => $this->safeMessage(
                    'Meta webhook unsubscribe did not complete: '.$e->getMessage()
                ),
            ];
        } catch (Throwable) {
            return [
                'attempted' => true,
                'unsubscribed' => false,
                'note' => 'Meta webhook unsubscribe did not complete due to an unexpected error.',
            ];
        }
    }

    /**
     * @return array{display_name: string, phone_number: ?string, waba_name: ?string}
     */
    private function verifyAssetAccess(string $wabaId, string $phoneNumberId, string $accessToken): array
    {
        try {
            $phone = $this->graph->get($phoneNumberId, $accessToken, [
                'fields' => 'id,display_phone_number,verified_name,status',
            ]);
        } catch (MetaGraphException $e) {
            throw new InvalidArgumentException($this->mapVerificationFailure($e, 'phone number'));
        }

        $returnedPhoneId = (string) ($phone['id'] ?? '');
        if ($returnedPhoneId === '' || $returnedPhoneId !== $phoneNumberId) {
            throw new InvalidArgumentException(
                'The Meta token did not resolve to the Phone Number ID from Embedded Signup.'
            );
        }

        try {
            $waba = $this->graph->get($wabaId, $accessToken, [
                'fields' => 'id,name,phone_numbers{id,display_phone_number,verified_name}',
            ]);
        } catch (MetaGraphException $e) {
            throw new InvalidArgumentException($this->mapVerificationFailure($e, 'WhatsApp Business Account'));
        }

        $returnedWabaId = (string) ($waba['id'] ?? '');
        if ($returnedWabaId === '' || $returnedWabaId !== $wabaId) {
            throw new InvalidArgumentException(
                'The Meta token did not resolve to the WhatsApp Business Account ID from Embedded Signup.'
            );
        }

        $phoneNumbers = data_get($waba, 'phone_numbers.data', []);
        if (! is_array($phoneNumbers)) {
            $phoneNumbers = [];
        }

        $matched = false;
        foreach ($phoneNumbers as $node) {
            if (is_array($node) && (string) ($node['id'] ?? '') === $phoneNumberId) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            throw new InvalidArgumentException(
                'Phone Number ID is not under the WhatsApp Business Account from Embedded Signup.'
            );
        }

        $displayName = (string) ($phone['verified_name'] ?? $phone['display_phone_number'] ?? 'WhatsApp number');

        return [
            'display_name' => $displayName !== '' ? $displayName : 'WhatsApp number',
            'phone_number' => isset($phone['display_phone_number']) ? (string) $phone['display_phone_number'] : null,
            'waba_name' => isset($waba['name']) ? (string) $waba['name'] : null,
        ];
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    private function registerPhone(string $phoneNumberId, string $accessToken, string $pin): array
    {
        try {
            $this->graph->post($phoneNumberId.'/register', $accessToken, [
                'messaging_product' => 'whatsapp',
                'pin' => $pin,
            ]);

            return [true, null];
        } catch (MetaGraphException $e) {
            if ($this->phoneAlreadyConnected($phoneNumberId, $accessToken)) {
                return [true, 'Phone number was already registered for Cloud API.'];
            }

            return [
                false,
                $this->safeMessage(
                    'Cloud API phone registration failed: '.$e->getMessage()
                    .' Messaging may stay blocked until the number is registered.'
                ),
            ];
        } catch (Throwable) {
            return [false, 'Cloud API phone registration failed due to an unexpected error.'];
        }
    }

    private function phoneAlreadyConnected(string $phoneNumberId, string $accessToken): bool
    {
        try {
            $phone = $this->graph->get($phoneNumberId, $accessToken, [
                'fields' => 'id,status',
            ]);
        } catch (Throwable) {
            return false;
        }

        return strtoupper((string) ($phone['status'] ?? '')) === 'CONNECTED';
    }

    private function pinFor(Business $business, string $phoneNumberId): string
    {
        $existing = $this->connections->listActiveForPlatform($business, PlatformIdentifier::WhatsappBusiness)
            ->first(fn (PlatformConnection $connection): bool => $connection->external_account_id === $phoneNumberId);

        $stored = is_array($existing?->credentials)
            ? trim((string) ($existing->credentials['two_step_pin'] ?? ''))
            : '';

        if (preg_match('/^\d{6}$/', $stored) === 1) {
            return $stored;
        }

        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function mapExchangeFailure(MetaGraphException $e): string
    {
        if ($e->retryable) {
            return 'Could not exchange the Embedded Signup code with Meta right now. Retry shortly.';
        }

        return $this->safeMessage(
            'Meta rejected the Embedded Signup code. It expires after five minutes — complete the flow again. '.$e->getMessage()
        );
    }

    private function mapVerificationFailure(MetaGraphException $e, string $assetLabel): string
    {
        if ($e->retryable) {
            return 'Could not verify the '.$assetLabel.' with Meta right now (temporary or network error). Retry shortly.';
        }

        $status = $e->httpStatus;
        $code = $e->providerErrorCode;

        if ($status === 401 || $code === 190) {
            return 'The Embedded Signup token is invalid or revoked. Complete the Meta flow again.';
        }

        if ($status === 403 || in_array($code, [10, 200, 230, 294], true)) {
            return 'This Meta authorization cannot access the '.$assetLabel.'. Complete Embedded Signup again and grant WhatsApp permissions.';
        }

        if ($status === 404 || $code === 100) {
            return 'Meta could not find that '.$assetLabel.' with this authorization.';
        }

        return $this->safeMessage(
            'Could not verify the '.$assetLabel.': '.$e->getMessage()
        );
    }

    private function safeMessage(string $message): string
    {
        $message = preg_replace('/\bEAAG?[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;
        $message = preg_replace('/client_secret=[^&\s]+/i', 'client_secret=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 400);
    }
}
