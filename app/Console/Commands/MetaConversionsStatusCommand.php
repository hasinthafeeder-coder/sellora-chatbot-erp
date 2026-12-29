<?php

namespace App\Console\Commands;

use App\Domain\Attribution\Models\MetaConversionEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Operator diagnostics for the Meta conversion outbox. Prints counts by
 * status/reason/error code only — never tokens, click ids or customer data.
 */
class MetaConversionsStatusCommand extends Command
{
    protected $signature = 'sellora:meta-conversions:status
                            {--business= : Limit to one business id}';

    protected $description = 'Show Meta Conversions API outbox status counts';

    public function handle(): int
    {
        $this->line('Platform kill switch (META_CAPI_ENABLED): '.(config('meta.capi.enabled') ? 'on' : 'off'));

        $rows = MetaConversionEvent::query()
            ->when($this->option('business'), fn ($q, $id) => $q->where('business_id', (int) $id))
            ->select('business_id', 'status', 'status_reason', 'last_error_code', DB::raw('count(*) as total'))
            ->groupBy('business_id', 'status', 'status_reason', 'last_error_code')
            ->orderBy('business_id')
            ->orderBy('status')
            ->get();

        if ($rows->isEmpty()) {
            $this->info('No Meta conversion events.');

            return self::SUCCESS;
        }

        $this->table(
            ['business_id', 'status', 'reason', 'last_error_code', 'count'],
            $rows->map(fn ($r) => [
                $r->business_id,
                $r->status instanceof \BackedEnum ? $r->status->value : $r->status,
                $r->status_reason ?? '—',
                $r->last_error_code ?? '—',
                (int) $r->total,
            ])->all(),
        );

        return self::SUCCESS;
    }
}
