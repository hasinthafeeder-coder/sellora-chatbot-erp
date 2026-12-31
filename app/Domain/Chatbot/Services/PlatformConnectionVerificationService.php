<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ConnectionVerificationStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphException;
use App\Domain\Chatbot\Models\PlatformConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Non-destructive Graph asset verification. Never sends customer messages.
 */
class PlatformConnectionVerificationService
{
    public function __construct(
        private readonly MetaGraphClient $graph,
        private readonly PageWebhookSubscriptionService $pageSubscriptions,
    ) {}

    /**
     * @return array{connection: PlatformConnection, ok: bool, message: string}
     */
    public function verify(PlatformConnection $connection, Business $business): array
    {
        if ((int) $connection->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Platform connection does not belong to this business.');
        }

        if ($connection->status === PlatformConnectionStatus::Disconnected) {
            throw new InvalidArgumentException('Disconnected connections cannot be verified. Reconnect first.');
        }

        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $token = trim((string) ($credentials['page_access_token'] ?? $credentials['access_token'] ?? ''));

        if ($token === '') {
            return $this->persistFailure(
                $connection,
                ConnectionVerificationStatus::ReauthorizationRequired,
                'missing_credentials',
                'Stored credentials are missing. Reconnect or replace the token.'
            );
        }

        try {
            $this->probe($connection, $token);

            $subscriptionNote = null;
            if (in_array($connection->platform, [PlatformIdentifier::FacebookMessenger, PlatformIdentifier::Instagram], true)
                && ! $connection->webhook_subscribed) {
                $subscription = $this->pageSubscriptions->subscribe($connection);
                $connection->webhook_subscribed = $subscription['subscribed'];
                $subscriptionNote = $subscription['note'];
                $metadata = is_array($connection->provider_metadata) ? $connection->provider_metadata : [];
                if (is_string($subscription['note'])) {
                    $metadata['webhook_note'] = $subscription['note'];
                }
                $metadata['messaging_ready'] = $subscription['subscribed'];
                $connection->provider_metadata = $metadata;
                $connection->save();
            }

            return DB::transaction(function () use ($connection, $subscriptionNote): array {
                /** @var PlatformConnection $locked */
                $locked = PlatformConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();

                $locked->verification_status = ConnectionVerificationStatus::AssetsValidated->value;
                $locked->last_verified_at = now();
                $locked->last_checked_at = now();
                $locked->last_error_category = null;

                if ($locked->status === PlatformConnectionStatus::Expired
                    || $locked->status === PlatformConnectionStatus::Error) {
                    $locked->status = PlatformConnectionStatus::Connected;
                }

                $locked->save();

                $message = 'Provider assets responded successfully. No customer message was sent.';
                if (is_string($subscriptionNote) && $subscriptionNote !== '') {
                    $message .= ' '.$subscriptionNote;
                }

                return [
                    'connection' => $locked->refresh(),
                    'ok' => true,
                    'message' => $message,
                ];
            });
        } catch (MetaGraphException $e) {
            $category = $this->categorizeGraphFailure($e);

            return $this->persistFailure(
                $connection,
                $category === 'token_revoked'
                    ? ConnectionVerificationStatus::ReauthorizationRequired
                    : ConnectionVerificationStatus::VerificationFailed,
                $category,
                $e->getMessage()
            );
        } catch (Throwable $e) {
            return $this->persistFailure(
                $connection,
                ConnectionVerificationStatus::VerificationFailed,
                'provider_error',
                'Verification failed due to an unexpected provider error. Retry later.'
            );
        }
    }

    private function probe(PlatformConnection $connection, string $token): void
    {
        $externalId = trim((string) ($connection->external_account_id ?? ''));
        if ($externalId === '') {
            throw new InvalidArgumentException('Connection is missing an external account identifier.');
        }

        $platform = $connection->platform;

        if ($platform === PlatformIdentifier::WhatsappBusiness) {
            $this->graph->get($externalId, $token, [
                'fields' => 'id,display_phone_number,verified_name',
            ]);

            return;
        }

        if ($platform === PlatformIdentifier::FacebookMessenger) {
            $this->graph->get($externalId, $token, [
                'fields' => 'id,name,access_token',
            ]);

            return;
        }

        if ($platform === PlatformIdentifier::Instagram) {
            $this->graph->get($externalId, $token, [
                'fields' => 'id,username,name',
            ]);

            return;
        }

        throw new InvalidArgumentException('Unsupported platform for verification.');
    }

    /**
     * @return array{connection: PlatformConnection, ok: bool, message: string}
     */
    private function persistFailure(
        PlatformConnection $connection,
        ConnectionVerificationStatus $verificationStatus,
        string $errorCategory,
        string $message,
    ): array {
        return DB::transaction(function () use ($connection, $verificationStatus, $errorCategory, $message): array {
            /** @var PlatformConnection $locked */
            $locked = PlatformConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();

            // Preserve working credentials on failed verify — do not disconnect.
            $locked->verification_status = $verificationStatus->value;
            $locked->last_checked_at = now();
            $locked->last_error_category = $errorCategory;

            if ($verificationStatus === ConnectionVerificationStatus::ReauthorizationRequired) {
                $locked->status = PlatformConnectionStatus::Expired;
            }

            $locked->save();

            return [
                'connection' => $locked->refresh(),
                'ok' => false,
                'message' => $message,
            ];
        });
    }

    private function categorizeGraphFailure(MetaGraphException $e): string
    {
        $status = $e->httpStatus;
        $code = $e->providerErrorCode;

        if ($status === 401 || $code === 190) {
            return 'token_revoked';
        }

        if ($status === 403 || in_array($code, [10, 200, 230, 294], true)) {
            return 'missing_permissions';
        }

        if ($status === 429) {
            return 'rate_limited';
        }

        return 'provider_error';
    }
}
