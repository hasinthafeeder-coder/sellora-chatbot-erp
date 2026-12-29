<?php

namespace App\Console\Commands;

use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventStatus;
use App\Domain\Integrations\Feeder\Models\FeederWebhookEvent;
use App\Domain\Integrations\Feeder\Services\FeederWebhookEventProcessor;
use App\Domain\Security\Services\SecurityAuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sweep for stored Feeder webhook events. Scheduled every 10 minutes without
 * options: only `accepted` events are processed. Held or failed events are
 * retried only by an operator passing --include-held / --include-failed, which
 * is audited. Processing locks each event row and re-checks connection, grant,
 * module entitlement, de-duplication, order state and quantities, so concurrent
 * workers apply an event at most once. Review-required, ignored and processed
 * events are never retried.
 */
class ProcessPendingFeederWebhooksCommand extends Command
{
    protected $signature = 'sellora:feeder-webhooks:process-pending
                            {--include-held : Also retry events held because the Feeder module was disabled (manual, audited)}
                            {--include-failed : Also retry events that failed with an unexpected error (manual, audited)}
                            {--older-than=5 : Only accepted events received at least this many minutes ago}
                            {--limit=200 : Maximum events to process}';

    protected $description = 'Process stored Feeder webhook events that were not applied';

    public function handle(FeederWebhookEventProcessor $processor, SecurityAuditLogger $audit): int
    {
        $statuses = [FeederWebhookEventStatus::Accepted];

        if ($this->option('include-held')) {
            $statuses[] = FeederWebhookEventStatus::Held;
        }

        if ($this->option('include-failed')) {
            $statuses[] = FeederWebhookEventStatus::Failed;
        }

        $cutoff = now()->subMinutes(max(0, (int) $this->option('older-than')));

        $ids = FeederWebhookEvent::query()
            ->whereIn('status', array_map(fn (FeederWebhookEventStatus $status): string => $status->value, $statuses))
            ->where(fn ($query) => $query
                ->where('status', '!=', FeederWebhookEventStatus::Accepted->value)
                ->orWhere('received_at', '<=', $cutoff))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        $manualRetry = count($statuses) > 1;
        if ($manualRetry) {
            $audit->record('feeder.webhook.manual_retry', null, null, [
                'include_held' => (bool) $this->option('include-held'),
                'include_failed' => (bool) $this->option('include-failed'),
                'event_ids' => $ids->map(fn ($id): int => (int) $id)->all(),
            ]);
        }

        $counts = [];
        foreach ($ids as $id) {
            $status = $processor->process((int) $id, $statuses);
            $key = $status?->value ?? 'missing';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $pruned = DB::table('feeder_webhook_nonces')->where('expires_at', '<', now())->delete();

        $this->info('Processed '.$ids->count().' event(s).');
        foreach ($counts as $status => $count) {
            $this->line("  {$status}: {$count}");
        }
        $this->line("  expired nonces pruned: {$pruned}");

        return self::SUCCESS;
    }
}
