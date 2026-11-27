<?php

namespace App\Domain\Chatbot\Jobs;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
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
 */
class ProcessPlatformWebhookEvent implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(
        MetaWebhookIngestService $ingest,
        WhatsAppInboundProcessor $whatsApp,
    ): void {
        /** @var PlatformWebhookEvent|null $event */
        $event = PlatformWebhookEvent::query()->whereKey($this->webhookEventId)->first();

        if ($event === null) {
            return;
        }

        if (in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }

        try {
            $payload = is_array($event->payload) ? $event->payload : [];
            $platform = $event->platform instanceof PlatformIdentifier
                ? $event->platform
                : PlatformIdentifier::from((string) $event->platform);

            $connection = $event->platform_connection_id
                ? PlatformConnection::query()->whereKey($event->platform_connection_id)->first()
                : $ingest->resolveConnection($platform, $payload);

            $hasInboundMessages = $this->payloadHasInboundMessages($payload);
            $hasStatuses = $this->payloadHasStatuses($payload);

            if ($platform === PlatformIdentifier::WhatsappBusiness) {
                if ($hasStatuses) {
                    $whatsApp->processStatusesOnly($payload);
                }

                if ($hasInboundMessages) {
                    if ($connection === null || ! $connection->isSuccessfullyConnected()) {
                        $event->status = 'ignored';
                        $event->error_message = 'No active platform connection for webhook asset.';
                        $event->processed_at = now();
                        $event->save();

                        return;
                    }

                    $event->platform_connection_id = $connection->id;
                    $event->business_id = $connection->business_id;
                    $event->save();

                    $whatsApp->processInboundMessages($event, $connection);
                }
            }

            $event->status = 'processed';
            $event->processed_at = now();
            $event->error_message = null;
            $event->save();
        } catch (Throwable $e) {
            Log::warning('platform_webhook_process_failed', [
                'webhook_event_id' => $this->webhookEventId,
                'error' => $this->redact($e->getMessage()),
            ]);

            $event->status = 'failed';
            $event->error_message = $this->redact($e->getMessage());
            $event->processed_at = now();
            $event->save();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasInboundMessages(array $payload): bool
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
    private function payloadHasStatuses(array $payload): bool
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

    private function redact(string $message): string
    {
        $redacted = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $redacted = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $redacted) ?? $redacted;

        return mb_substr($redacted, 0, 500);
    }
}
