<?php

namespace App\Console\Commands;

use App\Domain\Billing\Jobs\DeliverBillingNotification;
use App\Domain\Billing\Models\BillingNotification;
use Illuminate\Console\Command;

/**
 * Re-dispatches billing notifications whose delivery failed, up to
 * DeliverBillingNotification::MAX_ATTEMPTS. Does nothing while billing email
 * is disabled (rows stay "not sent" for manual follow-up).
 */
class RetryBillingNotificationsCommand extends Command
{
    protected $signature = 'sellora:billing-notifications:retry
                            {--limit=100 : Maximum notifications to retry in one run}';

    protected $description = 'Retry failed billing notification deliveries';

    public function handle(): int
    {
        if (! (bool) config('sellora.notifications.billing_email_enabled', false)) {
            $this->info('Billing email is disabled; nothing retried.');

            return self::SUCCESS;
        }

        $ids = BillingNotification::query()
            ->where('status', BillingNotification::STATUS_FAILED)
            ->where('attempts', '<', DeliverBillingNotification::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('failed_at')->orWhere('failed_at', '<=', now()->utc()->subMinutes(10)))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        foreach ($ids as $id) {
            DeliverBillingNotification::dispatch((int) $id);
        }

        $this->info('Retried '.count($ids).' billing notification(s).');

        return self::SUCCESS;
    }
}
