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
 * One delivery can carry several accounts, so it is stored as one event per
 * account and each event is resolved to its own tenant.
 *
 * Never treats AI processing as part of acceptance. Tenant resolution uses
 * platform_connections only (never a business id from the payload).
 */
class MetaWebhookIngestService
{
    /** Length of the provider_event_id and dedupe_key columns. */
    private const MAX_KEY_LENGTH = 255;

    public function __construct(
        private readonly MetaWebhookAccountSplitter $splitter,
    ) {}

    /**
     * Stores every account's part atomically, then queues one job per event.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $safeHeaders
     * @return non-empty-list<array{event: PlatformWebhookEvent, duplicate: bool}>
     */
    public function accept(PlatformIdentifier $platform, array $payload, array $safeHeaders = []): array
    {
        $correlationId = isset($safeHeaders['correlation_id']) && is_string($safeHeaders['correlation_id'])
            ? $safeHeaders['correlation_id']
            : null;

        $parts = $this->splitter->split($platform, $payload);

        $results = DB::transaction(fn (): array => array_map(
            fn (array $part): array => $this->store(
                $platform,
                $part['account_id'],
                $part['payload'],
                $safeHeaders,
                $correlationId,
            ),
            $parts,
        ));

        foreach ($results as $result) {
            $this->dispatchIfPending($result['event'], $result['duplicate'], $correlationId);
        }

        return $results;
    }

    public function resolveConnection(PlatformIdentifier $platform, ?string $externalAccountId): ?PlatformConnection
    {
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
     * @param  array<string, mixed>  $safeHeaders
     * @return array{event: PlatformWebhookEvent, duplicate: bool}
     */
    private function store(
        PlatformIdentifier $platform,
        ?string $externalAccountId,
        array $payload,
        array $safeHeaders,
        ?string $correlationId,
    ): array {
        $providerEventId = $this->extractProviderEventId($payload);
        $dedupeKey = $this->buildDedupeKey($platform, $externalAccountId, $providerEventId);
        $connection = $this->resolveConnection($platform, $externalAccountId);

        Log::log($connection === null ? 'warning' : 'info', 'meta_webhook_tenant_resolution', [
            'correlation_id' => $correlationId,
            'platform' => $platform->value,
            'external_account_id' => $externalAccountId,
            'platform_connection_id' => $connection?->id,
            'business_id' => $connection?->business_id,
            'resolved' => $connection !== null,
        ]);

        try {
            // Nested transaction: a duplicate must not abort the other accounts' inserts.
            $event = DB::transaction(fn (): PlatformWebhookEvent => PlatformWebhookEvent::query()->create([
                'platform' => $platform,
                'platform_connection_id' => $connection?->id,
                'business_id' => $connection?->business_id,
                'provider_event_id' => $providerEventId === null
                    ? null
                    : $this->fitKey($providerEventId),
                'dedupe_key' => $dedupeKey,
                'status' => 'accepted',
                'headers' => $safeHeaders,
                'payload' => $payload,
                'received_at' => now(),
            ]));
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

            return ['event' => $existing, 'duplicate' => true];
        }

        Log::info('meta_webhook_persisted', [
            'correlation_id' => $correlationId,
            'platform' => $platform->value,
            'webhook_event_id' => $event->id,
            'dedupe_key' => $dedupeKey,
            'external_account_id' => $externalAccountId,
            'platform_connection_id' => $connection?->id,
            'business_id' => $connection?->business_id,
        ]);

        return ['event' => $event, 'duplicate' => false];
    }

    private function dispatchIfPending(PlatformWebhookEvent $event, bool $duplicate, ?string $correlationId): void
    {
        if (! $duplicate) {
            ProcessPlatformWebhookEvent::dispatch($event->id);

            return;
        }

        // Meta redelivery after durable accept but before a worker claimed the job.
        if ($event->status === 'accepted' && $event->processed_at === null) {
            ProcessPlatformWebhookEvent::dispatch($event->id);

            Log::info('meta_webhook_duplicate_requeued', [
                'correlation_id' => $correlationId,
                'webhook_event_id' => $event->id,
                'dedupe_key' => $event->dedupe_key,
            ]);
        }
    }

    private function buildDedupeKey(
        PlatformIdentifier $platform,
        ?string $externalAccountId,
        ?string $providerEventId,
    ): string {
        if ($providerEventId === null) {
            // No stable provider id — still durable and unique per delivery attempt.
            return $platform->value.':delivery:'.Str::uuid()->toString();
        }

        return $this->fitKey(
            $platform->value.':'.($externalAccountId ?? 'unknown').':'.$providerEventId,
            $platform->value.':',
        );
    }

    /**
     * Batches join many message ids, so keys that exceed the column are hashed.
     */
    private function fitKey(string $key, string $prefix = ''): string
    {
        return strlen($key) <= self::MAX_KEY_LENGTH
            ? $key
            : $prefix.'sha256:'.hash('sha256', $key);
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
                    if (($change['field'] ?? null) === 'leadgen' && filled($value['leadgen_id'] ?? null)) {
                        $ids[] = 'leadgen:'.(string) $value['leadgen_id'];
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
                    $postbackMid = data_get($item, 'postback.mid');
                    if (filled($postbackMid)) {
                        $ids[] = 'postback:'.(string) $postbackMid;
                    }
                    if (is_array($item['referral'] ?? null)) {
                        $ids[] = 'referral:'.(string) data_get($item, 'sender.id', '').':'.(string) ($item['timestamp'] ?? '');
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
