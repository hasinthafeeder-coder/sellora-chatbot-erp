<?php

namespace App\Domain\Users\Jobs;

use App\Domain\Users\Services\PasswordResetService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Carries only the submitted email. The reset token is created inside the
 * worker, so it never appears in the queue or in failed_jobs.
 */
class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly string $email,
    ) {}

    public function handle(PasswordResetService $passwordReset): void
    {
        $passwordReset->sendLink($this->email);
    }
}
