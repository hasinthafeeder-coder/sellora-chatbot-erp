<?php

namespace App\Domain\Attribution\Jobs;

use App\Domain\Attribution\Services\MetaConversionDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one outbox row. Retries are scheduled on the row itself (bounded,
 * with backoff) rather than by the queue, so a queue retry can never resend
 * an event whose outcome is unknown.
 */
class DispatchMetaConversionEvent implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly int $eventId,
    ) {}

    public function handle(MetaConversionDispatcher $dispatcher): void
    {
        try {
            $dispatcher->dispatch($this->eventId);
        } catch (Throwable $e) {
            Log::warning('meta_capi.dispatch_job_failed', [
                'meta_conversion_event_id' => $this->eventId,
                'exception' => $e::class,
            ]);
        }
    }
}
