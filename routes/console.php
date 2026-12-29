<?php

use App\Domain\Attribution\Jobs\SyncMetaAdsSpend;
use App\Domain\FollowUps\Jobs\ProcessDueConversationFollowUps;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new ProcessDueConversationFollowUps)->everyFiveMinutes();
Schedule::job(new SyncMetaAdsSpend)->hourly();
Schedule::command('sellora:expire-stale-credit-reservations')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sellora:billing-renewal-reminders')->dailyAt('09:00')->timezone('Asia/Colombo')->withoutOverlapping();
Schedule::command('sellora:billing-notifications:retry')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('sellora:meta-conversions:dispatch-due')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('sellora:feeder-webhooks:process-pending')->everyTenMinutes()->withoutOverlapping();
