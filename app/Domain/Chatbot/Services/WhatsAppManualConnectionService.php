<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ConnectionVerificationStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphException;
use App\Domain\Chatbot\Models\PlatformConnection;
use InvalidArgumentException;
use Throwable;

/**
 * Manual WhatsApp Cloud API connection (tenant-pasted token + asset IDs).
 *
 * Verifies WABA and phone number access via Graph before marking Connected.
 * Does not use Embedded Signup or OAuth. Never logs or returns access tokens.
 * Meta App Secret is never requested from tenants.
 */
class WhatsAppManualConnectionService
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PlatformConnectionService $connections,
    ) {}

    /**
     * @param  array{
     *     waba_id: string,
     *     phone_number_id: string,
     *     access_token: string
     * }  $input
     */
    public function connect(Business $business, array $input): PlatformConnection
    {
        $wabaId = trim((string) ($input['waba_id'] ?? ''));
        $phoneNumberId = trim((string) ($input['phone_number_id'] ?? ''));
        $accessToken = trim((string) ($input['access_token'] ?? ''));

        if ($wabaId === '' || $phoneNumberId === '' || $accessToken === '') {
            throw new InvalidArgumentException(
                'WhatsApp Business Account ID, Phone Number ID, and Access Token are required.'
            );
        }

        if (! ctype_digit($wabaId) || ! ctype_digit($phoneNumberId)) {
            throw new InvalidArgumentException(
                'WABA ID and Phone Number ID must be numeric Meta identifiers.'
            );
        }

        $verified = $this->verifyAssetAccess($wabaId, $phoneNumberId, $accessToken);

        // Do not overwrite a different active WhatsApp number on this tenant.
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
            $webhookSubscribed = false;
            $webhookNote = $this->safeMessage(
                'Webhook app subscription failed: '.$e->getMessage()
                .' Confirm the Sellora callback URL and verify token in Meta Developer tools, then retry or subscribe the app manually.'
            );
        } catch (Throwable $e) {
            $webhookSubscribed = false;
            $webhookNote = 'Webhook app subscription failed due to an unexpected error. Subscribe the WhatsApp app manually in Meta if inbound messages do not arrive.';
        }

        $credentials = [
            'access_token' => $accessToken,
            'token_type' => 'bearer',
            'waba_id' => $wabaId,
            'phone_number_id' => $phoneNumberId,
            'connection_method' => 'manual',
        ];

        try {
            return $this->connections->upsertActiveConnection($business, [
                'platform' => PlatformIdentifier::WhatsappBusiness,
                'external_account_id' => $phoneNumberId,
                'display_name' => $verified['display_name'],
                'status' => PlatformConnectionStatus::Connected,
                'credentials' => $credentials,
                'token_expires_at' => null,
                'webhook_subscribed' => $webhookSubscribed,
                'last_checked_at' => now(),
                'last_verified_at' => now(),
                'verification_status' => ConnectionVerificationStatus::AssetsValidated->value,
                'last_error_category' => null,
                'outbound_enabled' => true,
                'provider_metadata' => [
                    'connection_method' => 'manual',
                    'waba_id' => $wabaId,
                    'waba_name' => $verified['waba_name'],
                    'phone_number' => $verified['phone_number'],
                    'graph_version' => config('meta.graph_version'),
                    'webhook_subscription_note' => $webhookNote,
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            throw $e;
        }
    }

    /**
     * @return array{display_name: string, phone_number: ?string, waba_name: ?string}
     */
    private function verifyAssetAccess(string $wabaId, string $phoneNumberId, string $accessToken): array
    {
        try {
            $phone = $this->graph->get($phoneNumberId, $accessToken, [
                'fields' => 'id,display_phone_number,verified_name',
            ]);
        } catch (MetaGraphException $e) {
            throw new InvalidArgumentException($this->mapVerificationFailure($e, 'phone number'));
        }

        $returnedPhoneId = (string) ($phone['id'] ?? '');
        if ($returnedPhoneId === '' || $returnedPhoneId !== $phoneNumberId) {
            throw new InvalidArgumentException(
                'The access token did not resolve to the Phone Number ID you entered. Confirm the ID in Meta WhatsApp → API Setup.'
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
                'The access token did not resolve to the WhatsApp Business Account ID you entered. Confirm the WABA ID in Meta Business Suite or the WhatsApp Manager.'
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
                'Phone Number ID is not under the WhatsApp Business Account you entered. Use matching WABA and phone number IDs from the same Meta WhatsApp asset.'
            );
        }

        $displayName = (string) ($phone['verified_name'] ?? $phone['display_phone_number'] ?? 'WhatsApp number');
        $phoneNumber = isset($phone['display_phone_number']) ? (string) $phone['display_phone_number'] : null;
        $wabaName = isset($waba['name']) ? (string) $waba['name'] : null;

        return [
            'display_name' => $displayName !== '' ? $displayName : 'WhatsApp number',
            'phone_number' => $phoneNumber,
            'waba_name' => $wabaName,
        ];
    }

    private function mapVerificationFailure(MetaGraphException $e, string $assetLabel): string
    {
        if ($e->retryable) {
            return 'Could not verify the '.$assetLabel.' with Meta right now (temporary or network error). Retry shortly.';
        }

        $status = $e->httpStatus;
        $code = $e->providerErrorCode;

        if ($status === 401 || $code === 190) {
            return 'Access token is invalid or revoked. Create a new permanent token in Meta Developer tools and paste it again. Sellora never stores a readable copy for you to retrieve.';
        }

        if ($status === 403 || in_array($code, [10, 200, 230, 294], true)) {
            return 'This access token cannot access the '.$assetLabel.'. Grant WhatsApp messaging permissions for the token and ensure it belongs to the same Meta business that owns the WABA.';
        }

        if ($status === 404 || $code === 100) {
            return 'Meta could not find that '.$assetLabel.' with this token. Double-check the ID and that the token can access it.';
        }

        return $this->safeMessage(
            'Could not verify the '.$assetLabel.': '.$e->getMessage()
        );
    }

    private function safeMessage(string $message): string
    {
        $message = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 400);
    }
}
