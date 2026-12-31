<?php

namespace App\Domain\Chatbot\Jobs;

use App\Domain\Attribution\Services\MetaPageLeadService;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingInboundProcessor;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookAccountSplitter;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookIngestService;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppInboundProcessor;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asynchronous Meta webhook processing after durable accept.
 *
 * Does not run Gemini or outbound HTTP inside the public webhook request.
 * Transient inbound AI failures after message persistence are retried with a
 * bounded attempts budget; they must not mark the event processed until AI
 * completes, is intentionally suppressed, or retries are exhausted.
 */
class ProcessPlatformWebhookEvent implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $webhookEventId) {}

    public function tries(): int
    {
        return max(1, (int) config('meta.whatsapp.inbound_ai_job_max_tries', 5));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        $backoff = config('meta.whatsapp.inbound_ai_job_backoff_seconds', [5, 15, 30, 60]);

        if (! is_array($backoff) || $backoff === []) {
            return [5, 15, 30, 60];
        }

        return array_values(array_map('intval', $backoff));
    }

    public function handle(
        MetaWebhookIngestService $ingest,
        WhatsAppInboundProcessor $whatsApp,
        MetaPageMessagingInboundProcessor $pageMessaging,
        MetaPageLeadService $pageLeads,
    ): void {
        /** @var PlatformWebhookEvent|null $event */
        $event = PlatformWebhookEvent::query()->whereKey($this->webhookEventId)->first();

        if ($event === null) {
            return;
        }

        if (in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }

        $splitter = app(MetaWebhookAccountSplitter::class);
        $finalAttempt = $this->attempts() >= $this->tries();

        try {
            $payload = is_array($event->payload) ? $event->payload : [];
            $platform = $event->platform instanceof PlatformIdentifier
                ? $event->platform
                : PlatformIdentifier::from((string) $event->platform);

            Log::info('platform_webhook_process_started', [
                'webhook_event_id' => $this->webhookEventId,
                'platform' => $platform->value,
                'business_id' => $event->business_id,
                'platform_connection_id' => $event->platform_connection_id,
                'attempt' => $this->attempts(),
                'max_tries' => $this->tries(),
                'final_attempt' => $finalAttempt,
            ]);

            if (($payload['object'] ?? null) !== $platform->metaWebhookObject()) {
                $event->status = 'ignored';
                $event->error_message = 'Payload object does not match the event platform.';
                $event->processed_at = now();
                $event->save();

                Log::warning('platform_webhook_ignored', [
                    'webhook_event_id' => $this->webhookEventId,
                    'reason' => 'object_platform_mismatch',
                    'platform' => $platform->value,
                    'object' => is_string($payload['object'] ?? null) ? mb_substr($payload['object'], 0, 64) : null,
                ]);

                return;
            }

            $parts = $splitter->split($platform, $payload);
            if (count($parts) > 1) {
                $this->splitMixedEvent($event, $ingest, $platform, $payload);

                return;
            }

            $connection = $this->resolveEventConnection($event, $ingest, $platform, $parts[0]['account_id']);

            if ($platform === PlatformIdentifier::WhatsappBusiness) {
                $this->processWhatsApp($event, $connection, $whatsApp, $payload, $finalAttempt);
            } elseif (in_array($platform, [
                PlatformIdentifier::FacebookMessenger,
                PlatformIdentifier::Instagram,
            ], true)) {
                $this->processPageMessaging($event, $connection, $pageMessaging, $pageLeads, $payload, $finalAttempt);
            } else {
                $event->status = 'ignored';
                $event->error_message = 'Unsupported messaging platform.';
                $event->processed_at = now();
                $event->save();

                Log::info('platform_webhook_ignored', [
                    'webhook_event_id' => $this->webhookEventId,
                    'reason' => 'unsupported_platform',
                    'platform' => $platform->value,
                ]);

                return;
            }
        } catch (WhatsAppInboundAiRetryableException $e) {
            Log::warning('platform_webhook_inbound_ai_retry', [
                'webhook_event_id' => $this->webhookEventId,
                'attempt' => $this->attempts(),
                'max_tries' => $this->tries(),
                'final_attempt' => $finalAttempt,
                'outcome' => $e->outcome->value,
                'conversation_id' => $e->conversationId,
                'provider_message_id' => $e->providerMessageId,
                'error' => $this->redact($e->getMessage()),
            ]);

            $event->status = 'failed';
            $event->error_message = $this->redact($e->getMessage());
            $event->processed_at = null;
            $event->save();

            if ($finalAttempt) {
                return;
            }

            throw $e;
        } catch (Throwable $e) {
            Log::warning('platform_webhook_process_failed', [
                'webhook_event_id' => $this->webhookEventId,
                'attempt' => $this->attempts(),
                'max_tries' => $this->tries(),
                'final_attempt' => $finalAttempt,
                'error_class' => class_basename($e),
                'error' => $this->redact($e->getMessage()),
            ]);

            $event->status = 'failed';
            $event->error_message = $this->redact($e->getMessage());
            // processed_at stays null while queue retries remain; set once terminal.
            $event->processed_at = $finalAttempt ? now() : null;
            $event->save();

            if (! $finalAttempt) {
                throw $e;
            }
        }
    }

    /**
     * Events stored before per-account splitting can still mix several accounts.
     * Re-ingest them as one event per account instead of processing under one tenant.
     *
     * @param  array<string, mixed>  $payload
     */
    private function splitMixedEvent(
        PlatformWebhookEvent $event,
        MetaWebhookIngestService $ingest,
        PlatformIdentifier $platform,
        array $payload,
    ): void {
        $results = $ingest->accept($platform, $payload, is_array($event->headers) ? $event->headers : []);
        $eventIds = array_map(fn (array $result): int => (int) $result['event']->id, $results);

        $event->status = 'ignored';
        $event->error_message = 'Mixed-account delivery split into per-account events.';
        $event->processed_at = now();
        $event->save();

        Log::info('platform_webhook_mixed_event_split', [
            'webhook_event_id' => $event->id,
            'platform' => $platform->value,
            'split_webhook_event_ids' => $eventIds,
        ]);
    }

    /**
     * The payload's own account decides the tenant; a stored connection is only
     * trusted when it belongs to that same account.
     */
    private function resolveEventConnection(
        PlatformWebhookEvent $event,
        MetaWebhookIngestService $ingest,
        PlatformIdentifier $platform,
        ?string $accountId,
    ): ?PlatformConnection {
        $stored = $event->platform_connection_id
            ? PlatformConnection::query()->whereKey($event->platform_connection_id)->first()
            : null;

        if ($stored !== null
            && $stored->platform === $platform
            && (string) $stored->external_account_id === $accountId) {
            return $stored;
        }

        $connection = $ingest->resolveConnection($platform, $accountId);

        if ($stored !== null) {
            Log::warning('platform_webhook_connection_mismatch', [
                'webhook_event_id' => $event->id,
                'platform' => $platform->value,
                'external_account_id' => $accountId,
                'stored_platform_connection_id' => $stored->id,
                'resolved_platform_connection_id' => $connection?->id,
            ]);
        }

        if ($stored !== null || $connection !== null) {
            $event->platform_connection_id = $connection?->id;
            $event->business_id = $connection?->business_id;
            $event->save();
        }

        return $connection;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processWhatsApp(
        PlatformWebhookEvent $event,
        ?PlatformConnection $connection,
        WhatsAppInboundProcessor $whatsApp,
        array $payload,
        bool $finalAttempt,
    ): void {
        $hasInboundMessages = $this->payloadHasWhatsAppInboundMessages($payload);
        $hasStatuses = $this->payloadHasWhatsAppStatuses($payload);

        // Statuses for an unknown account are ignored below, never applied.
        if ($hasStatuses && $connection !== null) {
            $whatsApp->processStatusesOnly($connection, $payload);
        }

        if ($hasInboundMessages || ($hasStatuses && $connection === null)) {
            if ($connection === null || ! $connection->isSuccessfullyConnected()) {
                $phoneNumberId = $this->extractWhatsAppPhoneNumberId($payload);
                $event->status = 'ignored';
                $event->error_message = 'No active platform connection for webhook asset.';
                $event->processed_at = now();
                $event->save();

                Log::warning('platform_webhook_ignored', [
                    'webhook_event_id' => $event->id,
                    'reason' => $connection === null ? 'unknown_account' : 'no_active_connection',
                    'platform' => PlatformIdentifier::WhatsappBusiness->value,
                    'phone_number_id' => $phoneNumberId,
                    'platform_connection_id' => $connection?->id,
                    'connection_status' => $connection?->status?->value,
                ]);

                return;
            }

            $event->platform_connection_id = $connection->id;
            $event->business_id = $connection->business_id;
            $event->save();

            Log::info('platform_webhook_whatsapp_inbound_ready', [
                'webhook_event_id' => $event->id,
                'business_id' => $connection->business_id,
                'platform_connection_id' => $connection->id,
                'phone_number_id' => $connection->external_account_id,
                'has_statuses' => $hasStatuses,
            ]);

            $whatsApp->processInboundMessages(
                $event,
                $connection,
                recoveryFinalAttempt: $finalAttempt,
            );
        } elseif (! $hasStatuses) {
            Log::info('platform_webhook_ignored', [
                'webhook_event_id' => $event->id,
                'reason' => 'no_whatsapp_messages_or_statuses',
                'platform' => PlatformIdentifier::WhatsappBusiness->value,
            ]);
        }

        $event->status = 'processed';
        $event->processed_at = now();
        $event->error_message = null;
        $event->save();

        Log::info('platform_webhook_processed', [
            'webhook_event_id' => $event->id,
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
            'business_id' => $event->business_id,
            'platform_connection_id' => $event->platform_connection_id,
            'had_inbound_messages' => $hasInboundMessages,
            'had_statuses' => $hasStatuses,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processPageMessaging(
        PlatformWebhookEvent $event,
        ?PlatformConnection $connection,
        MetaPageMessagingInboundProcessor $pageMessaging,
        MetaPageLeadService $pageLeads,
        array $payload,
        bool $finalAttempt,
    ): void {
        $hasLeadgen = $pageLeads->payloadHasLeadgen($payload);
        $hasMessaging = $this->payloadHasPageMessaging($payload);

        if (! $hasLeadgen && ! $hasMessaging) {
            $event->status = 'ignored';
            $event->error_message = 'No Page Messaging inbound events in payload.';
            $event->processed_at = now();
            $event->save();

            return;
        }

        $pageId = is_scalar(data_get($payload, 'entry.0.id')) ? (string) data_get($payload, 'entry.0.id') : '';
        $leadConnection = $connection;
        if ($hasLeadgen && ($leadConnection === null || ! $leadConnection->isSuccessfullyConnected())) {
            $leadConnection = $pageLeads->resolveConnectionForPage($pageId);
        }

        if ($hasLeadgen) {
            if ($leadConnection === null || ! $leadConnection->isSuccessfullyConnected()) {
                Log::warning('platform_webhook_ignored', [
                    'webhook_event_id' => $event->id,
                    'reason' => 'unknown_leadgen_page',
                    'platform' => $event->platform->value,
                    'external_account_id' => $pageId !== '' ? $pageId : null,
                ]);
            } else {
                $event->platform_connection_id = $leadConnection->id;
                $event->business_id = $leadConnection->business_id;
                $event->save();
                $pageLeads->processWebhook($leadConnection, $payload);
            }
        }

        if (! $hasMessaging) {
            if ($hasLeadgen && ($leadConnection === null || ! $leadConnection->isSuccessfullyConnected())) {
                $event->status = 'ignored';
                $event->error_message = 'No active platform connection for Page leadgen webhook asset.';
            } else {
                $event->status = 'processed';
                $event->error_message = null;
            }
            $event->processed_at = now();
            $event->save();

            return;
        }

        if ($connection === null || ! $connection->isSuccessfullyConnected()) {
            $event->status = 'ignored';
            $event->error_message = 'No active platform connection for Page Messaging webhook asset. OAuth Page binding remains required for live traffic.';
            $event->processed_at = now();
            $event->save();

            Log::warning('platform_webhook_ignored', [
                'webhook_event_id' => $event->id,
                'reason' => $connection === null ? 'unknown_account' : 'no_active_connection',
                'platform' => $event->platform->value,
                'external_account_id' => data_get($payload, 'entry.0.id'),
                'platform_connection_id' => $connection?->id,
                'connection_status' => $connection?->status?->value,
            ]);

            return;
        }

        $event->platform_connection_id = $connection->id;
        $event->business_id = $connection->business_id;
        $event->save();

        $pageMessaging->processInboundMessages(
            $event,
            $connection,
            recoveryFinalAttempt: $finalAttempt,
        );

        $event->status = 'processed';
        $event->processed_at = now();
        $event->error_message = null;
        $event->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasWhatsAppInboundMessages(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $messages = data_get($change, 'value.messages');
                if (is_array($messages) && $messages !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasWhatsAppStatuses(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $statuses = data_get($change, 'value.statuses');
                if (is_array($statuses) && $statuses !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasPageMessaging(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $messaging = $entry['messaging'] ?? null;
            if (is_array($messaging) && $messaging !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractWhatsAppPhoneNumberId(array $payload): ?string
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $phoneNumberId = data_get($change, 'value.metadata.phone_number_id');
                if (filled($phoneNumberId)) {
                    return (string) $phoneNumberId;
                }
            }
        }

        return null;
    }

    private function redact(string $message): string
    {
        $redacted = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $redacted = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $redacted) ?? $redacted;
        $redacted = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $redacted) ?? $redacted;

        return mb_substr($redacted, 0, 500);
    }
}
