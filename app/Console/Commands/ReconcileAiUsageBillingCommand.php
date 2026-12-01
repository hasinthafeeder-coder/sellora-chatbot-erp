<?php

namespace App\Console\Commands;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\AiUsageBillingReconciliationService;
use App\Domain\Businesses\Models\Business;
use Illuminate\Console\Command;

/**
 * Platform-operator reconciliation for AI usage period summaries.
 *
 * Not exposed as a public HTTP endpoint. Defaults to dry-run.
 */
class ReconcileAiUsageBillingCommand extends Command
{
    protected $signature = 'sellora:reconcile-ai-usage-billing
                            {--business= : Business ID to scope reconciliation}
                            {--period= : Period key YYYY-MM}
                            {--repair : Apply summary repairs (default is dry-run)}';

    protected $description = 'Reconcile AI usage period summaries against the immutable ledger (dry-run by default)';

    public function handle(AiUsageBillingReconciliationService $reconciliation): int
    {
        $businessId = $this->option('business');
        $period = $this->option('period');
        $repair = (bool) $this->option('repair');

        $business = null;
        if ($businessId !== null && $businessId !== '') {
            if (! ctype_digit((string) $businessId)) {
                $this->error('Business ID must be a positive integer.');

                return self::FAILURE;
            }

            $business = Business::query()->find((int) $businessId);
            if ($business === null) {
                $this->error('Business not found.');

                return self::FAILURE;
            }
        }

        try {
            $report = $reconciliation->reconcile(
                business: $business,
                periodKey: is_string($period) && $period !== '' ? $period : null,
                dryRun: ! $repair,
            );
        } catch (BillingException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($report['dry_run'] ? 'Dry-run reconciliation report' : 'Repair reconciliation report');
        $this->table(
            ['Metric', 'Count'],
            [
                ['Checked periods', $report['checked']],
                ['Matched', $report['matched']],
                ['Mismatched', $report['mismatched']],
                ['Repaired', $report['repaired']],
                ['Missing summaries', $report['missing_summary']],
                ['Created summaries', $report['created_summary']],
            ]
        );

        foreach ($report['periods'] as $periodResult) {
            if ($periodResult['status'] === 'matched') {
                continue;
            }

            $this->warn(sprintf(
                'Business %s (%s) period %s → %s [%s]',
                $periodResult['business_id'],
                $periodResult['business_name'],
                $periodResult['period_key'],
                $periodResult['status'],
                implode(', ', $periodResult['discrepancies'] ?: ['n/a'])
            ));
            $this->line('  expected: '.json_encode($periodResult['expected']));
            $this->line('  actual:   '.json_encode($periodResult['actual']));
        }

        if ($report['dry_run'] && ($report['mismatched'] > 0 || $report['missing_summary'] > 0)) {
            $this->comment('Re-run with --repair to update derived summaries only. Ledger entries are never modified.');
        }

        return self::SUCCESS;
    }
}
