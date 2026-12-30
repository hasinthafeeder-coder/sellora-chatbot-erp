<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * AI cost per customer reply for one tenant, from ai_request_events.
 */
class AiReplyCostReport
{
    /**
     * Latest replies first. `unpriced_calls` > 0 means cost_usd is incomplete.
     *
     * @return Collection<int, \stdClass>
     */
    public function replies(Business $business, int $days, int $limit): Collection
    {
        return $this->events($business, $days)
            ->whereNotNull('reply_key')
            ->groupBy('reply_key')
            ->selectRaw('reply_key, max(conversation_id) as conversation_id, max(created_at) as last_call_at')
            ->selectRaw('count(*) as calls, count(*) - count(cost_usd) as unpriced_calls, sum(cost_usd) as cost_usd')
            ->selectRaw('sum(input_tokens) as input_tokens, sum(cached_input_tokens) as cached_input_tokens')
            ->selectRaw('sum(output_tokens) as output_tokens, sum(thinking_tokens) as thinking_tokens')
            ->selectRaw('sum(duration_ms) as duration_ms')
            ->orderByDesc('last_call_at')
            ->limit(max(1, $limit))
            ->toBase()
            ->get();
    }

    /**
     * @return array{replies: int, calls: int, unpriced_calls: int, ungrouped_calls: int, cost_usd: ?string}
     */
    public function totals(Business $business, int $days): array
    {
        $row = $this->events($business, $days)
            ->selectRaw('count(distinct reply_key) as replies, count(*) as calls')
            ->selectRaw('count(*) - count(cost_usd) as unpriced_calls, count(*) - count(reply_key) as ungrouped_calls')
            ->selectRaw('sum(case when reply_key is not null then cost_usd end) as cost_usd')
            ->toBase()
            ->first();

        return [
            'replies' => (int) $row->replies,
            'calls' => (int) $row->calls,
            'unpriced_calls' => (int) $row->unpriced_calls,
            'ungrouped_calls' => (int) $row->ungrouped_calls,
            'cost_usd' => $row->cost_usd !== null ? (string) $row->cost_usd : null,
        ];
    }

    /**
     * @return Builder<AiRequestEvent>
     */
    private function events(Business $business, int $days): Builder
    {
        return AiRequestEvent::query()
            ->where('business_id', $business->id)
            ->where('created_at', '>=', now()->subDays(max(1, $days)));
    }
}
