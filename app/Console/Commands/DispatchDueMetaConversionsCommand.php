<?php

namespace App\Console\Commands;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Jobs\DispatchMetaConversionEvent;
use App\Domain\Attribution\Models\MetaConversionEvent;
use Illuminate\Console\Command;

/**
 * Safety net for the Meta conversion outbox: queues rows that are due
 * (pending, retry_scheduled, blocked re-checks) and rows whose processing
 * lease expired (the worker parks those as action_required — never resends).
 * The worker re-checks every gate, so queueing a row twice is harmless.
 */
class DispatchDueMetaConversionsCommand extends Command
{
    protected $signature = 'sellora:meta-conversions:dispatch-due
                            {--limit=200 : Maximum events to queue in one run}';

    protected $description = 'Queue due Meta Conversions API outbox events';

    public function handle(): int
    {
        $now = now();

        $ids = MetaConversionEvent::query()
            ->where(function ($q) use ($now): void {
                $q->where(function ($due) use ($now): void {
                    $due->whereIn('status', array_map(fn ($s) => $s->value, MetaConversionEventStatus::dispatchable()))
                        ->where(fn ($t) => $t->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now));
                })->orWhere(function ($stale) use ($now): void {
                    $stale->where('status', MetaConversionEventStatus::Processing->value)
                        ->where('locked_until', '<', $now);
                });
            })
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        foreach ($ids as $id) {
            DispatchMetaConversionEvent::dispatch((int) $id);
        }

        $this->info('Queued '.count($ids).' Meta conversion event(s).');

        return self::SUCCESS;
    }
}
