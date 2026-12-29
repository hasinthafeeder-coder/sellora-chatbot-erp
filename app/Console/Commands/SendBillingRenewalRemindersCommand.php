<?php

namespace App\Console\Commands;

use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Services\SubscriptionNotifier;
use App\Domain\Businesses\Models\Business;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Reminds billing owners before their paid period ends: "upcoming renewal"
 * for active PayHere agreements, "expiring" for manual (bank transfer) periods.
 * One reminder per owner per paid-through date (deduplicated in the outbox).
 */
class SendBillingRenewalRemindersCommand extends Command
{
    protected $signature = 'sellora:billing-renewal-reminders
                            {--days= : Days ahead of the paid-through date (default: SELLORA_RENEWAL_REMINDER_DAYS)}';

    protected $description = 'Queue renewal / expiry reminders for subscriptions ending soon';

    public function handle(SubscriptionNotifier $notifier): int
    {
        $days = $this->option('days') !== null
            ? max(1, (int) $this->option('days'))
            : max(1, (int) config('sellora.billing.renewal_reminder_days', 7));

        $now = CarbonImmutable::now('UTC');
        $horizon = $now->addDays($days);

        $rows = BillingSubscription::query()
            ->whereNotNull('billing_owner_id')
            ->whereIn('status', [BillingSubscriptionStatus::Active, BillingSubscriptionStatus::Cancelled])
            ->groupBy('billing_owner_id')
            ->selectRaw('billing_owner_id, MAX(current_period_ends_at) AS paid_through')
            ->havingRaw('MAX(current_period_ends_at) > ? AND MAX(current_period_ends_at) <= ?', [$now, $horizon])
            ->get();

        $sent = 0;
        foreach ($rows as $row) {
            $owner = BillingOwner::query()->find($row->billing_owner_id);
            if ($owner === null) {
                continue;
            }

            $paidThrough = CarbonImmutable::parse((string) $row->paid_through, 'UTC');
            $latest = BillingSubscription::query()
                ->where('billing_owner_id', $owner->id)
                ->where('current_period_ends_at', $paidThrough)
                ->orderByDesc('id')
                ->first();
            $business = $latest !== null ? Business::query()->find($latest->business_id) : null;
            if ($business === null) {
                continue;
            }

            $autoRenews = PayHereAgreement::query()
                ->where('billing_owner_id', $owner->id)
                ->whereIn('status', [PayHereAgreementStatus::Active->value, PayHereAgreementStatus::PaymentFailed->value])
                ->exists();

            $notifier->renewalReminder($business, $owner, $paidThrough, $autoRenews);
            $sent++;
        }

        $this->info("Processed {$sent} renewal reminder(s).");

        return self::SUCCESS;
    }
}
