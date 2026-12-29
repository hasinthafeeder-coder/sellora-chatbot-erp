<?php

namespace App\Console\Commands;

use App\Domain\Billing\Services\CreditAccountService;
use Illuminate\Console\Command;

/**
 * Releases AI credit holds left behind by abandoned reservations.
 */
class ExpireStaleCreditReservationsCommand extends Command
{
    protected $signature = 'sellora:expire-stale-credit-reservations
                            {--limit=500 : Maximum reservations to expire in one run}';

    protected $description = 'Expire AI credit reservations past expires_at + grace and release their holds';

    public function handle(CreditAccountService $credits): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $expired = $credits->expireStaleReservations(limit: $limit);

        $this->info("Expired {$expired} stale credit reservation(s).");

        return self::SUCCESS;
    }
}
