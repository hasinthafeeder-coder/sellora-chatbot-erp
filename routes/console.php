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
