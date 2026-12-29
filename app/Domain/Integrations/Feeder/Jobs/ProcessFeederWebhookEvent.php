<?php

namespace App\Domain\Integrations\Feeder\Jobs;

use App\Domain\Integrations\Feeder\Services\FeederWebhookEventProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one stored Feeder webhook event. The row's status is the source of
 * truth; failed rows are retried by `sellora:feeder-webhooks:process-pending`.
 */
class ProcessFeederWebhookEvent implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $eventId,
    ) {}

    public function handle(FeederWebhookEventProcessor $processor): void
    {
        try {
            $processor->process($this->eventId);
        } catch (Throwable $e) {
            Log::warning('feeder.webhook.process_job_failed', [
                'feeder_webhook_event_id' => $this->eventId,
                'exception' => $e::class,
            ]);
        }
    }
}
