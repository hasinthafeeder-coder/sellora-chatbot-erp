<?php

namespace App\Domain\Integrations\Feeder\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Integrations\Feeder\Client\FeederApiException;
use App\Domain\Integrations\Feeder\Client\FeederIntegrationClient;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Tenant Feeder connection lifecycle (connect / status / revoke).
 *
 * Eligibility is fetched and presented separately from technical connection
 * status. requires_review / PACKAGE_ENTITLEMENT_UNAVAILABLE never implies
 * package activation.
 */
class FeederConnectionService
{
    public function __construct(
        private readonly FeederIntegrationClient $client,
    ) {}

    public static function externalTenantIdFor(Business $business): string
    {
        return 'sellora:business:'.$business->id;
    }

    public function findActiveForBusiness(Business $business): ?FeederConnection
    {
        return FeederConnection::query()
            ->where('business_id', $business->id)
            ->where('status', FeederConnectionStatus::Connected->value)
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->first();
    }

    public function findLatestForBusiness(Business $business): ?FeederConnection
    {
        return FeederConnection::query()
            ->where('business_id', $business->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Bind a one-time Feeder grant token to this Sellora business after verifying
     * the grant against Feeder's Integration API.
     */
    public function connect(Business $business, string $grantToken): FeederConnection
    {
        if (! $this->client->isConfigured()) {
            throw new InvalidArgumentException(
                'Feeder integration is not configured on this Sellora server.'
            );
        }

        $grantToken = trim($grantToken);
        if ($grantToken === '' || ! str_starts_with($grantToken, 'igt_')) {
            throw new InvalidArgumentException(
                'A valid Feeder grant token is required (prefix igt_).'
            );
        }

        $existing = $this->findActiveForBusiness($business);
        if ($existing !== null) {
            throw new InvalidArgumentException(
                'This business already has an active Feeder connection. Revoke it before connecting again.'
            );
        }

        try {
            $grantPayload = $this->unwrapData($this->client->currentGrant($grantToken));
            $companyPayload = $this->unwrapData($this->client->company($grantToken));
            $eligibilityPayload = $this->unwrapData($this->client->eligibility($grantToken));
        } catch (FeederApiException $e) {
            throw new InvalidArgumentException($this->safeConnectMessage($e));
        }

        $this->assertGrantAcceptable($business, $grantPayload, $companyPayload);

        $externalTenantId = self::externalTenantIdFor($business);

        return DB::transaction(function () use (
            $business,
            $grantToken,
            $grantPayload,
            $companyPayload,
            $eligibilityPayload,
            $externalTenantId,
        ) {
            $locked = $this->findActiveForBusiness($business);
            if ($locked !== null) {
                throw new InvalidArgumentException(
                    'This business already has an active Feeder connection. Revoke it before connecting again.'
                );
            }

            $connection = FeederConnection::query()->create([
                'business_id' => $business->id,
                'grant_uuid' => (string) $grantPayload['grant_uuid'],
                'grant_token' => $grantToken,
                'feeder_company_uuid' => (string) ($companyPayload['company_uuid'] ?? $grantPayload['company_uuid']),
                'external_business_id' => (string) ($companyPayload['external_business_id'] ?? ''),
                'environment_namespace' => (string) ($grantPayload['environment_namespace'] ?? ''),
                'external_tenant_id' => $externalTenantId,
                'status' => FeederConnectionStatus::Connected,
                'company_name' => isset($companyPayload['name']) ? (string) $companyPayload['name'] : null,
                'scopes' => is_array($grantPayload['scopes'] ?? null) ? $grantPayload['scopes'] : [],
                'authorized_at' => $this->parseTime($grantPayload['authorized_at'] ?? null),
                'expires_at' => $this->parseTime($grantPayload['expires_at'] ?? null),
                'last_verified_at' => now(),
                'last_eligibility_status' => (string) ($eligibilityPayload['status'] ?? ''),
                'last_eligibility_reason_codes' => is_array($eligibilityPayload['reason_codes'] ?? null)
                    ? $eligibilityPayload['reason_codes']
                    : [],
                'last_eligibility_hints' => is_array($eligibilityPayload['hints'] ?? null)
                    ? $eligibilityPayload['hints']
                    : [],
                'last_eligibility_at' => now(),
            ]);

            return $connection->fresh();
        });
    }

    /**
     * Live connection + eligibility snapshot. Eligibility never upgrades
     * technical connection into commercial activation.
     *
     * @return array{
     *     configured: bool,
     *     connection: array<string, mixed>,
     *     eligibility: array<string, mixed>|null,
     *     remote_error: string|null
     * }
     */
    public function status(Business $business, bool $refreshRemote = true): array
    {
        $configured = $this->client->isConfigured();
        $record = $this->findLatestForBusiness($business);

        $connection = [
            'present' => $record !== null,
            'technically_connected' => $record?->isTechnicallyConnected() ?? false,
            'status' => $record?->status?->value,
            'grant_uuid' => $record?->grant_uuid,
            'feeder_company_uuid' => $record?->feeder_company_uuid,
            'external_business_id' => $record?->external_business_id,
            'environment_namespace' => $record?->environment_namespace,
            'company_name' => $record?->company_name,
            'authorized_at' => $record?->authorized_at?->toIso8601String(),
            'expires_at' => $record?->expires_at?->toIso8601String(),
            'revoked_at' => $record?->revoked_at?->toIso8601String(),
            'last_verified_at' => $record?->last_verified_at?->toIso8601String(),
            'external_tenant_id' => $record?->external_tenant_id,
        ];

        $eligibility = null;
        $remoteError = null;

        if ($record !== null && $record->isTechnicallyConnected() && $configured && $refreshRemote) {
            try {
                $grantPayload = $this->unwrapData($this->client->currentGrant($record->grant_token));
                $companyPayload = $this->unwrapData($this->client->company($record->grant_token));
                $eligibilityPayload = $this->unwrapData($this->client->eligibility($record->grant_token));

                $record->forceFill([
                    'grant_uuid' => (string) ($grantPayload['grant_uuid'] ?? $record->grant_uuid),
                    'feeder_company_uuid' => (string) ($companyPayload['company_uuid'] ?? $record->feeder_company_uuid),
                    'external_business_id' => (string) ($companyPayload['external_business_id'] ?? $record->external_business_id),
                    'environment_namespace' => (string) ($grantPayload['environment_namespace'] ?? $record->environment_namespace),
                    'company_name' => isset($companyPayload['name']) ? (string) $companyPayload['name'] : $record->company_name,
                    'scopes' => is_array($grantPayload['scopes'] ?? null) ? $grantPayload['scopes'] : $record->scopes,
                    'authorized_at' => $this->parseTime($grantPayload['authorized_at'] ?? null) ?? $record->authorized_at,
                    'expires_at' => $this->parseTime($grantPayload['expires_at'] ?? null),
                    'last_verified_at' => now(),
                    'last_eligibility_status' => (string) ($eligibilityPayload['status'] ?? ''),
                    'last_eligibility_reason_codes' => is_array($eligibilityPayload['reason_codes'] ?? null)
                        ? $eligibilityPayload['reason_codes']
                        : [],
                    'last_eligibility_hints' => is_array($eligibilityPayload['hints'] ?? null)
                        ? $eligibilityPayload['hints']
                        : [],
                    'last_eligibility_at' => now(),
                ])->save();

                $record = $record->fresh();
                $connection['technically_connected'] = true;
                $connection['status'] = $record->status->value;
                $connection['company_name'] = $record->company_name;
                $connection['last_verified_at'] = $record->last_verified_at?->toIso8601String();

                $eligibility = $this->presentEligibility($eligibilityPayload);
            } catch (FeederApiException $e) {
                if (in_array($e->errorCode, ['GRANT_REVOKED', 'GRANT_EXPIRED', 'GRANT_INVALID'], true)) {
                    $record->forceFill([
                        'status' => $e->errorCode === 'GRANT_REVOKED'
                            ? FeederConnectionStatus::Revoked
                            : FeederConnectionStatus::Invalid,
                        'revoked_at' => $e->errorCode === 'GRANT_REVOKED' ? ($record->revoked_at ?? now()) : $record->revoked_at,
                        'revocation_reason' => $record->revocation_reason ?? $e->errorCode,
                        'last_verified_at' => now(),
                    ])->save();

                    $record = $record->fresh();
                    app(FeederCatalogService::class)->forgetForBusiness($business, $record);

                    $connection['technically_connected'] = false;
                    $connection['status'] = $record->status->value;
                    $connection['revoked_at'] = $record->revoked_at?->toIso8601String();
                }

                $remoteError = $this->safeStatusMessage($e);
                $eligibility = $this->cachedEligibility($record->fresh());
            } catch (Throwable) {
                $remoteError = 'Unable to refresh Feeder status right now.';
                $eligibility = $this->cachedEligibility($record);
            }
        } elseif ($record !== null) {
            $eligibility = $this->cachedEligibility($record);
        }

        return [
            'configured' => $configured,
            'connection' => $connection,
            'eligibility' => $eligibility,
            'remote_error' => $remoteError,
        ];
    }

    public function revoke(Business $business, ?string $reason = null): FeederConnection
    {
        $connection = $this->findActiveForBusiness($business);

        if ($connection === null) {
            $latest = $this->findLatestForBusiness($business);
            if ($latest !== null && $latest->status === FeederConnectionStatus::Revoked) {
                return $latest;
            }

            throw new InvalidArgumentException('No active Feeder connection to revoke for this business.');
        }

        if ($this->client->isConfigured()) {
            try {
                $this->client->revokeGrant($connection->grant_token, $reason);
            } catch (FeederApiException $e) {
                // Idempotent remote revoke: already-revoked / unknown grant still clears local state.
                if (! in_array($e->errorCode, ['GRANT_REVOKED', 'GRANT_INVALID'], true)) {
                    throw new InvalidArgumentException($this->safeStatusMessage($e));
                }
            }
        }

        $connection->forceFill([
            'status' => FeederConnectionStatus::Revoked,
            'revoked_at' => now(),
            'revocation_reason' => $reason !== null && trim($reason) !== ''
                ? substr(trim($reason), 0, 255)
                : 'revoked_by_sellora_tenant',
            'last_verified_at' => now(),
        ])->save();

        $fresh = $connection->fresh();
        // Lazy resolve avoids a constructor cycle with FeederCatalogService.
        app(FeederCatalogService::class)->forgetForBusiness($business, $fresh);

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $grantPayload
     * @param  array<string, mixed>  $companyPayload
     */
    private function assertGrantAcceptable(Business $business, array $grantPayload, array $companyPayload): void
    {
        $status = (string) ($grantPayload['status'] ?? '');
        if ($status !== 'active') {
            throw new InvalidArgumentException('The Feeder grant is not active.');
        }

        $expectedEnv = (string) config('feeder.expected_environment', '');
        $grantEnv = (string) ($grantPayload['environment_namespace'] ?? '');
        if ($expectedEnv !== '' && $grantEnv !== $expectedEnv) {
            throw new InvalidArgumentException(
                'The Feeder grant environment does not match this Sellora environment.'
            );
        }

        $expectedTenant = self::externalTenantIdFor($business);
        $boundTenant = $grantPayload['external_tenant_id'] ?? null;
        if (is_string($boundTenant) && $boundTenant !== '' && $boundTenant !== $expectedTenant) {
            throw new InvalidArgumentException(
                'This Feeder grant is already bound to a different Sellora business.'
            );
        }

        $companyUuid = (string) ($companyPayload['company_uuid'] ?? $grantPayload['company_uuid'] ?? '');
        if ($companyUuid === '') {
            throw new InvalidArgumentException('Feeder did not return a company identity for this grant.');
        }

        $other = FeederConnection::query()
            ->where('feeder_company_uuid', $companyUuid)
            ->where('status', FeederConnectionStatus::Connected->value)
            ->whereNull('revoked_at')
            ->where('business_id', '!=', $business->id)
            ->exists();

        if ($other) {
            throw new InvalidArgumentException(
                'That Feeder company is already connected to another Sellora business.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function unwrapData(array $payload): array
    {
        $data = $payload['data'] ?? $payload;

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function presentEligibility(array $payload): array
    {
        $status = (string) ($payload['status'] ?? '');
        $reasons = is_array($payload['reason_codes'] ?? null) ? $payload['reason_codes'] : [];
        $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];

        return [
            'status' => $status,
            'reason_codes' => $reasons,
            'hints' => $hints,
            'evaluated_at' => $payload['evaluated_at'] ?? null,
            'package_activated' => false,
            'commercially_eligible' => $status === 'eligible',
            'requires_human_review' => $status === 'requires_review',
            'summary' => $this->eligibilitySummary($status, $reasons),
        ];
    }

    private function cachedEligibility(?FeederConnection $record): ?array
    {
        if ($record === null || $record->last_eligibility_status === null) {
            return null;
        }

        return $this->presentEligibility([
            'status' => $record->last_eligibility_status,
            'reason_codes' => $record->last_eligibility_reason_codes ?? [],
            'hints' => $record->last_eligibility_hints ?? [],
            'evaluated_at' => $record->last_eligibility_at?->toIso8601String(),
        ]);
    }

    /**
     * @param  list<string>|array<int, mixed>  $reasons
     */
    private function eligibilitySummary(string $status, array $reasons): string
    {
        if ($status === 'requires_review') {
            if (in_array('PACKAGE_ENTITLEMENT_UNAVAILABLE', $reasons, true)) {
                return 'Connected technically, but package entitlement is unavailable. This does not activate a commercial package.';
            }

            return 'Connected technically, but eligibility requires review. This does not activate a commercial package.';
        }

        if ($status === 'ineligible') {
            return 'Feeder reports this company as ineligible for Sellora integration.';
        }

        if ($status === 'eligible') {
            return 'Feeder reports this company as eligible.';
        }

        return 'Eligibility status is unavailable.';
    }

    private function safeConnectMessage(FeederApiException $e): string
    {
        return match ($e->errorCode) {
            'GRANT_INVALID', 'GRANT_REVOKED', 'GRANT_EXPIRED' => 'The Feeder grant token is invalid or no longer active.',
            'SERVICE_UNAUTHORIZED', 'SIGNATURE_INVALID' => 'Sellora could not authenticate to Feeder. Check server integration credentials.',
            'NOT_READY' => 'Feeder integration is not reachable or not ready.',
            'ENVIRONMENT_MISMATCH' => 'Feeder rejected the request due to an environment mismatch.',
            'COMPANY_NOT_ACTIVE' => 'The Feeder company linked to this grant is not active.',
            default => 'Feeder rejected the grant token. Confirm the token was copied correctly and is still active.',
        };
    }

    private function safeStatusMessage(FeederApiException $e): string
    {
        return match ($e->errorCode) {
            'GRANT_REVOKED' => 'Feeder reports this grant has been revoked.',
            'GRANT_EXPIRED' => 'Feeder reports this grant has expired.',
            'GRANT_INVALID' => 'Feeder no longer recognizes this grant.',
            'NOT_READY' => 'Feeder integration is not reachable or not ready.',
            'SERVICE_UNAUTHORIZED', 'SIGNATURE_INVALID' => 'Sellora could not authenticate to Feeder.',
            default => 'Feeder status refresh failed ('.$e->errorCode.').',
        };
    }

    private function parseTime(mixed $value): ?\Illuminate\Support\Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
