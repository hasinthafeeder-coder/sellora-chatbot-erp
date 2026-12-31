<?php

namespace App\Domain\Users\Jobs;

use App\Domain\Users\Services\TeamInvitationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Carries only the invitation id. The link token is created inside the worker, so
 * it never appears in the queue or in failed_jobs.
 */
class SendTeamInvitation implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly int $invitationId,
    ) {}

    public function handle(TeamInvitationService $invitations): void
    {
        $invitations->sendLink($this->invitationId);
    }
}
