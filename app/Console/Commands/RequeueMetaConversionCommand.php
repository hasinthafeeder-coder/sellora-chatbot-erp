<?php

namespace App\Console\Commands;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Jobs\DispatchMetaConversionEvent;
use App\Domain\Attribution\Models\MetaConversionEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Manual recovery for one event in action_required or failed.
 *
 * Meta does not deduplicate business-messaging events: only requeue after
 * confirming in Events Manager (Test Events / event_id search) that the event
 * was NOT received. Requires --confirm-not-received.
 */
class RequeueMetaConversionCommand extends Command
{
    protected $signature = 'sellora:meta-conversions:requeue
                            {event : meta_conversion_events.id}
                            {--confirm-not-received : I verified in Meta Events Manager that this event was not received}';

    protected $description = 'Requeue one action_required/failed Meta conversion event after manual verification';

    public function handle(): int
    {
        if (! $this->option('confirm-not-received')) {
            $this->error('Refusing to requeue without --confirm-not-received (Meta does not deduplicate these events).');

            return self::FAILURE;
        }

        $eventId = (int) $this->argument('event');

        $event = DB::transaction(function () use ($eventId): ?MetaConversionEvent {
            $event = MetaConversionEvent::query()->whereKey($eventId)->lockForUpdate()->first();
            if ($event === null || ! in_array($event->status, [
                MetaConversionEventStatus::ActionRequired,
                MetaConversionEventStatus::Failed,
            ], true)) {
                return null;
            }

            $event->forceFill([
                'status' => MetaConversionEventStatus::Pending->value,
                'status_reason' => 'operator_requeued',
                'attempts' => 0,
                'next_attempt_at' => null,
                'claim_token' => null,
                'locked_until' => null,
                'failed_at' => null,
            ])->save();

            return $event;
        });

        if ($event === null) {
            $this->error('Event not found or not in action_required/failed.');

            return self::FAILURE;
        }

        Log::info('meta_capi.event_requeued', [
            'business_id' => $event->business_id,
            'meta_conversion_event_id' => $event->id,
        ]);

        DispatchMetaConversionEvent::dispatch($event->id);
        $this->info('Event '.$event->id.' requeued.');

        return self::SUCCESS;
    }
}
