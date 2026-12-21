<?php

namespace App\Domain\FollowUps\Jobs;

use App\Domain\Businesses\Models\Business;
use App\Domain\FollowUps\Services\ConversationFollowUpService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Scans enabled businesses for abandoned conversations and dispatches due follow-ups.
 */
class ProcessDueConversationFollowUps implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function handle(ConversationFollowUpService $followUps): void
    {
        Business::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->chunkById(50, function ($businesses) use ($followUps): void {
                foreach ($businesses as $business) {
                    $followUps->scanBusiness($business);
                }
            });

        $followUps->processDueBatch(100);
    }
}
