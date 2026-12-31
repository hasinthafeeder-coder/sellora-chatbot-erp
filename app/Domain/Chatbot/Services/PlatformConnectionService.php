<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tenant-scoped platform connection queries, OAuth upsert, and safe disconnection.
 *
 * Never logs or returns decrypted credentials to callers outside this domain boundary.
 * Cross-tenant claiming of an active external account is rejected (no transfer workflow).
 */
class PlatformConnectionService
{
    /**
     * @return Collection<int, PlatformConnection>
     */
    public function listForBusiness(Business $business): Collection
    {
        return PlatformConnection::query()
            ->where('business_id', $business->id)
            ->orderBy('platform')
            ->orderByDesc('updated_at')
            ->get();
    }

    public function findForBusiness(Business $business, int $connectionId): ?PlatformConnection
    {
        return PlatformConnection::query()
            ->where('business_id', $business->id)
            ->whereKey($connectionId)
            ->first();
    }

    /**
     * Soft-disconnect: clear credentials, disable outbound, preserve audit row.
     *
     * Does not revoke remote Meta assets. Requires explicit confirmation from the caller.
     */
    public function disconnect(PlatformConnection $connection, Business $business, bool $confirmed = false): PlatformConnection
    {
        if ((int) $connection->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Platform connection does not belong to this business.');
        }

        if (! $confirmed) {
            throw new InvalidArgumentException(
                'Disconnect confirmation is required. This removes local credentials for this channel only; remote Meta assets are not deleted.'
            );
        }

        return DB::transaction(function () use ($connection): PlatformConnection {
            /** @var PlatformConnection $locked */
            $locked = PlatformConnection::query()
                ->whereKey($connection->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->status = PlatformConnectionStatus::Disconnected;
            $locked->credentials = null;
            $locked->webhook_subscribed = false;
            $locked->outbound_enabled = false;
            $locked->verification_status = null;
            $locked->last_error_category = null;
            $locked->disconnected_at = now();
            $locked->save();

            return $locked->refresh();
        });
    }

    /**
     * Most recent active (non-disconnected) connection for a platform on this business, if any.
     *
     * Prefer {@see listActiveForPlatform()} or lookup by external_account_id when multiple
     * distinct Pages / phone numbers may be connected simultaneously.
     */
    public function findActiveForPlatform(Business $business, PlatformIdentifier $platform): ?PlatformConnection
    {
        return $this->listActiveForPlatform($business, $platform)->first();
    }

    /**
     * All active (non-disconnected) connections for a platform on this business.
     *
     * @return Collection<int, PlatformConnection>
     */
    public function listActiveForPlatform(Business $business, PlatformIdentifier $platform): Collection
    {
        return PlatformConnection::query()
            ->where('business_id', $business->id)
            ->where('platform', $platform->value)
            ->whereNull('disconnected_at')
            ->where('status', '!=', PlatformConnectionStatus::Disconnected->value)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Guard reconnect / upsert races for a specific external account.
     *
     * Multiple distinct Pages or WhatsApp phone numbers may be active on the same business.
     * The same external account must not be claimed by another business (see
     * {@see assertExternalAccountAvailable()} and the partial unique index).
     * Same-account reconnects refresh credentials via upsert and are allowed.
     */
    public function assertNoConflictingActiveAccount(
        Business $business,
        PlatformIdentifier $platform,
        string $externalAccountId,
    ): void {
        $this->assertExternalAccountAvailable($platform, $externalAccountId, $business);
    }

    /**
     * Persist or refresh an active connection after successful OAuth asset binding.
     *
     * @param  array{
     *     platform: PlatformIdentifier|string,
     *     external_account_id: string,
     *     meta_user_id?: string|null,
     *     display_name?: string|null,
     *     status?: PlatformConnectionStatus|string,
     *     credentials?: array<string, mixed>|string|null,
     *     token_expires_at?: \DateTimeInterface|string|null,
     *     webhook_subscribed?: bool,
     *     last_checked_at?: \DateTimeInterface|string|null,
     *     outbound_enabled?: bool,
     *     provider_metadata?: array<string, mixed>|null,
     *     verification_status?: string|null,
     *     last_verified_at?: \DateTimeInterface|string|null,
     *     last_error_category?: string|null,
     *     granted_scopes?: list<string>|null
     * }  $attributes
     */
    public function upsertActiveConnection(Business $business, array $attributes): PlatformConnection
    {
        $platform = $attributes['platform'] instanceof PlatformIdentifier
            ? $attributes['platform']
            : PlatformIdentifier::from((string) $attributes['platform']);

        if (! IntegrationRegistry::isKnown($platform)) {
            throw new InvalidArgumentException('Unknown messaging platform.');
        }

        $externalAccountId = trim((string) ($attributes['external_account_id'] ?? ''));
        if ($externalAccountId === '') {
            throw new InvalidArgumentException('External account identifier is required.');
        }

        $status = $attributes['status'] ?? PlatformConnectionStatus::Connected;
        if (! $status instanceof PlatformConnectionStatus) {
            $status = PlatformConnectionStatus::from((string) $status);
        }

        $credentials = $this->normalizeCredentials($attributes['credentials'] ?? null);

        try {
            return DB::transaction(function () use ($business, $platform, $externalAccountId, $status, $attributes, $credentials): PlatformConnection {
                // Serialize connect/reconnect for this tenant so concurrent binds
                // cannot race past assertNoConflictingActiveAccount (phantom dual-active).
                Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();

                $this->assertNoConflictingActiveAccount($business, $platform, $externalAccountId);
                $this->assertExternalAccountAvailable($platform, $externalAccountId, $business);

                /** @var PlatformConnection|null $existing */
                $existing = PlatformConnection::query()
                    ->where('business_id', $business->id)
                    ->where('platform', $platform->value)
                    ->where('external_account_id', $externalAccountId)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    $existing = new PlatformConnection([
                        'business_id' => $business->id,
                        'platform' => $platform,
                        'external_account_id' => $externalAccountId,
                    ]);
                }

                $existing->fill([
                    'meta_user_id' => array_key_exists('meta_user_id', $attributes)
                        ? $this->normalizeMetaUserId($attributes['meta_user_id'])
                        : $existing->meta_user_id,
                    'display_name' => $attributes['display_name'] ?? $existing->display_name,
                    'status' => $status,
                    'credentials' => $credentials,
                    'token_expires_at' => $attributes['token_expires_at'] ?? null,
                    'webhook_subscribed' => (bool) ($attributes['webhook_subscribed'] ?? false),
                    'last_checked_at' => $attributes['last_checked_at'] ?? now(),
                    'last_verified_at' => $attributes['last_verified_at'] ?? $existing->last_verified_at,
                    'verification_status' => $attributes['verification_status'] ?? $existing->verification_status,
                    'last_error_category' => array_key_exists('last_error_category', $attributes)
                        ? $attributes['last_error_category']
                        : $existing->last_error_category,
                    'outbound_enabled' => (bool) ($attributes['outbound_enabled'] ?? true),
                    'provider_metadata' => $attributes['provider_metadata'] ?? $existing->provider_metadata,
                    'granted_scopes' => $attributes['granted_scopes'] ?? $existing->granted_scopes,
                    'disconnected_at' => null,
                ]);
                $existing->save();

                return $existing->refresh();
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new InvalidArgumentException(
                    'This external messaging account is already linked to another Sellora business.'
                );
            }

            throw $e;
        }
    }

    /**
     * Domain helper for tests / seeding realistic rows.
     *
     * @param  array{
     *     platform: PlatformIdentifier|string,
     *     external_account_id: string,
     *     meta_user_id?: string|null,
     *     display_name?: string|null,
     *     status?: PlatformConnectionStatus|string,
     *     credentials?: array<string, mixed>|string|null,
     *     token_expires_at?: \DateTimeInterface|string|null,
     *     webhook_subscribed?: bool,
     *     last_checked_at?: \DateTimeInterface|string|null,
     *     outbound_enabled?: bool,
     *     provider_metadata?: array<string, mixed>|null
     * }  $attributes
     */
    public function recordConnection(Business $business, array $attributes): PlatformConnection
    {
        $platform = $attributes['platform'] instanceof PlatformIdentifier
            ? $attributes['platform']
            : PlatformIdentifier::from((string) $attributes['platform']);

        if (! IntegrationRegistry::isKnown($platform)) {
            throw new InvalidArgumentException('Unknown messaging platform.');
        }

        $externalAccountId = trim((string) ($attributes['external_account_id'] ?? ''));
        if ($externalAccountId === '') {
            throw new InvalidArgumentException('External account identifier is required.');
        }

        $status = $attributes['status'] ?? PlatformConnectionStatus::Connected;
        if (! $status instanceof PlatformConnectionStatus) {
            $status = PlatformConnectionStatus::from((string) $status);
        }

        $credentials = $this->normalizeCredentials($attributes['credentials'] ?? null);

        if ($status->isSuccessfullyConnected()) {
            $this->assertExternalAccountAvailable($platform, $externalAccountId, $business);
        }

        return DB::transaction(function () use ($business, $platform, $externalAccountId, $status, $attributes, $credentials): PlatformConnection {
            $connection = PlatformConnection::query()->create([
                'business_id' => $business->id,
                'platform' => $platform,
                'external_account_id' => $externalAccountId,
                'meta_user_id' => $this->normalizeMetaUserId($attributes['meta_user_id'] ?? null),
                'display_name' => $attributes['display_name'] ?? null,
                'status' => $status,
                'credentials' => $credentials,
                'token_expires_at' => $attributes['token_expires_at'] ?? null,
                'webhook_subscribed' => (bool) ($attributes['webhook_subscribed'] ?? false),
                'last_checked_at' => $attributes['last_checked_at'] ?? null,
                'outbound_enabled' => (bool) ($attributes['outbound_enabled'] ?? $status->isSuccessfullyConnected()),
                'provider_metadata' => $attributes['provider_metadata'] ?? null,
                'disconnected_at' => $status === PlatformConnectionStatus::Disconnected ? now() : null,
            ]);

            return $connection->refresh();
        });
    }

    private function assertExternalAccountAvailable(
        PlatformIdentifier $platform,
        string $externalAccountId,
        Business $business,
    ): void {
        $claimed = PlatformConnection::query()
            ->where('platform', $platform->value)
            ->where('external_account_id', $externalAccountId)
            ->whereNull('disconnected_at')
            ->where('status', '!=', PlatformConnectionStatus::Disconnected->value)
            ->where('business_id', '!=', $business->id)
            ->exists();

        if ($claimed) {
            throw new InvalidArgumentException(
                'This external messaging account is already linked to another Sellora business.'
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeCredentials(mixed $credentials): ?array
    {
        if ($credentials === null || $credentials === '') {
            return null;
        }

        if (is_array($credentials)) {
            return $credentials;
        }

        if (is_string($credentials)) {
            return ['access_token' => $credentials];
        }

        throw new InvalidArgumentException('Credentials must be an array or opaque token string.');
    }

    private function normalizeMetaUserId(mixed $metaUserId): ?string
    {
        if (! is_string($metaUserId) && ! is_numeric($metaUserId)) {
            return null;
        }

        $value = trim((string) $metaUserId);

        return $value !== '' ? $value : null;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;
        $message = $e->getMessage();

        return $sqlState === '23505'
            || $driverCode === 19
            || str_contains($message, 'UNIQUE constraint failed')
            || str_contains($message, 'Duplicate entry');
    }
}
