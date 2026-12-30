<?php

namespace App\Console\Commands;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\AiCreditMeteringService;
use App\Domain\Billing\Services\AiPriceSyncService;
use Illuminate\Console\Command;

/**
 * Loads AI prices and the exchange rate used for credit charges. With credit limits on
 * (the default), no tenant gets AI until this has run once.
 */
class SyncAiPricesCommand extends Command
{
    protected $signature = 'sellora:sync-ai-prices
        {--usd-lkr= : LKR per 1 USD, for example 300.50. Needed on the first run}
        {--check : Only check that the configured model can be priced; change nothing}';

    protected $description = 'Load AI model prices and the USD to LKR rate used for AI credit charges';

    public function handle(AiPriceSyncService $prices, AiCreditMeteringService $metering): int
    {
        if (! $this->option('check')) {
            $rate = trim((string) $this->option('usd-lkr'));

            try {
                $result = $prices->sync($rate === '' ? null : $rate);
            } catch (BillingException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            foreach ($result['cards_created'] as $card) {
                $this->line('Price added: '.$card);
            }
            foreach ($result['cards_retired'] as $card) {
                $this->line('Old future price switched off: '.$card);
            }
            $this->line('USD to LKR: '.$result['fx_rate'].($result['fx_created'] ? ' (new)' : ' (unchanged)'));
        }

        $check = $prices->check();
        if ($check['ok']) {
            $this->info("{$check['model']}: priced. Each AI call reserves LKR {$check['amount_lkr']} of credits before charging the real cost.");

            return self::SUCCESS;
        }

        $this->error("{$check['model']}: cannot be priced ({$check['reason']}).");
        if (! $metering->meteringEnabled() || ! $metering->enforcementEnabled()) {
            $this->warn('Credit limits are off, so AI still runs, but usage is not charged.');

            return $this->option('check') ? self::SUCCESS : self::FAILURE;
        }
        $this->error('Credit limits are on: AI is paused for every tenant until this is fixed.');

        return self::FAILURE;
    }
}
