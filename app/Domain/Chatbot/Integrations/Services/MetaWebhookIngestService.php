<?php

namespace App\Domain\Chatbot\Integrations\Services;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Durably accepts Meta webhook deliveries before HTTP acknowledgement.
 *
 * Never treats AI processing as part of acceptance. Tenant resolution uses
 * platform_connections only (never a business id from the payload).
 */
class MetaWebhookIngestService
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $safeHeaders
     * @return array{event: PlatformWebhookEvent, duplicate: bool}
     */
    public function accept(PlatformIdentifier $platform, array $payload, array $safeHeaders = []): array
    {
        $dedupeKey = $this->buildDedupeKey($platform, $payload);
        $externalAccountId = $this->extractExternalAccountId($platform, $payload);
        $connection = $this->resolveConnection($platform, $payload);
        $correlationId = isset($safeHeaders['correlation_id']) && is_string($safeHeaders['correlation_id'])
            ? $safeHeaders['correlation_id']
            : null;

        Log::info('meta_webhook_tenant_resolution', [
            'correlation_id' => $correlationId,
            'platform' => $platform->value,
            'external_account_id' => $externalAccountId,
            'platform_connection_id' => $connection?->id,
            'business_id' => $connection?->business_id,
            'resolved' => $connection !== null,
        ]);

        try {
            $event = DB::transaction(function () use ($platform, $payload, $safeHeaders, $dedupeKey, $connection): PlatformWebhookEvent {
                return PlatformWebhookEvent::query()->create([
                    'platform' => $platform,
                    'platform_connection_id' => $connection?->id,
                    'business_id' => $connection?->business_id,
                    'provider_event_id' => $this->extractProviderEventId($payload),
                    'dedupe_key' => $dedupeKey,
                    'status' => 'accepted',
                    'headers' => $safeHeaders,
                    'payload' => $payload,
                    'received_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            /** @var PlatformWebhookEvent|null $existing */
            $existing = PlatformWebhookEvent::query()
                ->where('platform', $platform->value)
                ->where('dedupe_key', $dedupeKey)
                ->first();

            if ($existing === null) {
                throw $e;
            }

            Log::info('meta_webhook_duplicate_delivery', [
                'correlation_id' => $correlationId,
                'platform' => $platform->value,
                'webhook_event_id' => $existing->id,
                'dedupe_key' => $dedupeKey,
                'existing_status' => $existing->status,
                'external_account_id' => $externalAccountId,
                'business_id' => $existing->business_id,
            ]);

            // Meta redelivery after durable accept but before a worker claimed the job.
            if ($existing->status === 'accepted' && $existing->processed_at === null) {
                ProcessPlatformWebhookEvent::dispatch($existing->id);

                Log::info('meta_webhook_duplicate_requeued', [
                    'correlation_id' => $correlationId,
                    'webhook_event_id' => $existing->id,
                    'dedupe_key' => $dedupeKey,
                ]);
            }

            return ['event' => $existing, 'duplicate' => true];
        }

        ProcessPlatformWebhookEvent::dispatch($event->id);

        Log::info('meta_webhook_persisted', [
            'correlation_id' => $correlationId,
            'platform' => $platform->value,
            'webhook_event_id' => $event->id,
            'dedupe_key' => $dedupeKey,
            'external_account_id' => $externalAccountId,
            'platform_connection_id' => $connection?->id,
            'business_id' => $connection?->business_id,
            'job_dispatched' => true,
        ]);

        return ['event' => $event, 'duplicate' => false];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function resolveConnection(PlatformIdentifier $platform, array $payload): ?PlatformConnection
    {
        $externalAccountId = $this->extractExternalAccountId($platform, $payload);

        if ($externalAccountId === null) {
            return null;
        }

        return PlatformConnection::query()
            ->where('platform', $platform->value)
            ->where('external_account_id', $externalAccountId)
            ->whereNull('disconnected_at')
            ->where('status', '!=', 'disconnected')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function buildDedupeKey(PlatformIdentifier $platform, array $payload): string
    {
        $providerEventId = $this->extractProviderEventId($payload);
        if ($providerEventId !== null) {
            return $platform->value.':'.$providerEventId;
        }

        // No stable provider id — still durable and unique per delivery attempt.
        return $platform->value.':delivery:'.Str::uuid()->toString();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractProviderEventId(array $payload): ?string
    {
        $entries = $payload['entry'] ?? null;
        if (! is_array($entries) || $entries === []) {
            return null;
        }

        $ids = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $changes = $entry['changes'] ?? [];
            if (is_array($changes)) {
                foreach ($changes as $change) {
                    if (! is_array($change)) {
                        continue;
                    }
                    $value = $change['value'] ?? [];
                    if (! is_array($value)) {
                        continue;
                    }
                    $messages = $value['messages'] ?? [];
                    if (is_array($messages)) {
                        foreach ($messages as $message) {
                            if (is_array($message) && filled($message['id'] ?? null)) {
                                $ids[] = (string) $message['id'];
                            }
                        }
                    }
                    $statuses = $value['statuses'] ?? [];
                    if (is_array($statuses)) {
                        foreach ($statuses as $status) {
                            if (is_array($status) && filled($status['id'] ?? null)) {
                                $ids[] = 'status:'.(string) $status['id'].':'.(string) ($status['status'] ?? '');
                            }
                        }
                    }
                }
            }

            $messaging = $entry['messaging'] ?? [];
            if (is_array($messaging)) {
                foreach ($messaging as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $mid = data_get($item, 'message.mid');
                    if (filled($mid)) {
                        $ids[] = (string) $mid;
                    }
                }
            }
        }

        if ($ids === []) {
            return null;
        }

        sort($ids);

        return implode('|', array_values(array_unique($ids)));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractExternalAccountId(PlatformIdentifier $platform, array $payload): ?string
    {
        $entries = $payload['entry'] ?? null;
        if (! is_array($entries)) {
            return null;
        }

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            if ($platform === PlatformIdentifier::WhatsappBusiness) {
                $changes = $entry['changes'] ?? [];
                if (! is_array($changes)) {
                    continue;
                }
                foreach ($changes as $change) {
                    $phoneNumberId = data_get($change, 'value.metadata.phone_number_id');
                    if (filled($phoneNumberId)) {
                        return (string) $phoneNumberId;
                    }
                }
            }

            if (in_array($platform, [PlatformIdentifier::FacebookMessenger, PlatformIdentifier::Instagram], true)) {
                if (filled($entry['id'] ?? null)) {
                    return (string) $entry['id'];
                }
            }
        }

        return null;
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
