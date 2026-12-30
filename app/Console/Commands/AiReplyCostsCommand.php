<?php

namespace App\Console\Commands;

use App\Domain\AI\Services\AiReplyCostReport;
use App\Domain\Businesses\Models\Business;
use Illuminate\Console\Command;

class AiReplyCostsCommand extends Command
{
    protected $signature = 'sellora:ai-reply-costs
                            {--business= : Business id or slug (required)}
                            {--days=7 : How many days back to look}
                            {--limit=50 : Number of latest replies to list}';

    protected $description = 'Show Gemini tokens and USD cost per customer reply for one business';

    public function handle(AiReplyCostReport $report): int
    {
        $selector = trim((string) $this->option('business'));
        $business = $selector === '' ? null : Business::query()
            ->where(ctype_digit($selector) ? 'id' : 'slug', $selector)
            ->first();

        if ($business === null) {
            $this->error('Pass an existing business: --business=<id or slug>.');

            return self::FAILURE;
        }

        $days = max(1, (int) $this->option('days'));
        $totals = $report->totals($business, $days);

        $this->info("{$business->name} (id={$business->id}), last {$days} day(s)");
        $this->table(
            ['Reply', 'Conversation', 'Calls', 'Input', 'Cached', 'Output', 'Thinking', 'AI time (ms)', 'Cost (USD)'],
            $report->replies($business, $days, (int) $this->option('limit'))->map(fn (object $row): array => [
                mb_substr($row->reply_key, 0, 15),
                $row->conversation_id ?? '-',
                $row->calls,
                $row->input_tokens ?? '-',
                $row->cached_input_tokens ?? '-',
                $row->output_tokens ?? '-',
                $row->thinking_tokens ?? '-',
                $row->duration_ms,
                $this->cost($row->cost_usd).((int) $row->unpriced_calls > 0 ? " ({$row->unpriced_calls} call(s) unknown)" : ''),
            ])->all(),
        );

        $average = $totals['replies'] > 0 && $totals['cost_usd'] !== null
            ? (string) ((float) $totals['cost_usd'] / $totals['replies'])
            : null;

        $this->line("Replies: {$totals['replies']}   AI calls: {$totals['calls']}   Average cost per reply: ".$this->cost($average).' USD');

        if ($totals['unpriced_calls'] > 0) {
            $this->warn("{$totals['unpriced_calls']} call(s) have no known cost (failed calls, or a model missing from config/ai_pricing.php).");
        }
        if ($totals['ungrouped_calls'] > 0) {
            $this->warn("{$totals['ungrouped_calls']} call(s) are not linked to a reply (logged before this feature).");
        }

        return self::SUCCESS;
    }

    private function cost(string|float|null $value): string
    {
        return $value === null ? 'unknown' : number_format((float) $value, 6, '.', '');
    }
}
