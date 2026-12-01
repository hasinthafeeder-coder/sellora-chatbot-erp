<?php

namespace App\Domain\Analytics\Services;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Enums\AiTokenUsageSource;
use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\Conversations\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aggregates durable AI gateway reliability metrics.
 *
 * Source of truth: ai_request_events (one row per finalized AiGateway::generate call).
 * Recovery outcomes additionally use customer message metadata when present.
 * Never reads application log files. Never conflates with successful_ai_reply billing.
 */
class AiGatewayReliabilityAnalytics
{
    /**
     * @return array<string, mixed>
     */
    public function forBusiness(int $businessId, CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $base = AiRequestEvent::query()
            ->where('business_id', $businessId)
            ->whereBetween('created_at', [$startsAt, $endsAt]);

        $metrics = $this->aggregateFromQuery(clone $base);
        $metrics['recovery'] = $this->recoveryMetricsForBusiness($businessId, $startsAt, $endsAt);
        $metrics['definitions'] = $this->definitions();

        return $metrics;
    }

    /**
     * Platform-wide totals (all businesses, including null business_id rows if any).
     *
     * @return array<string, mixed>
     */
    public function platformTotals(CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $base = AiRequestEvent::query()
            ->whereBetween('created_at', [$startsAt, $endsAt]);

        $metrics = $this->aggregateFromQuery(clone $base);
        $metrics['recovery'] = $this->recoveryMetricsPlatform($startsAt, $endsAt);
        $metrics['definitions'] = $this->definitions();

        return $metrics;
    }

    /**
     * Subquery for Super Admin tenant table joins (no N+1).
     *
     * Columns: business_id, ai_attempts, ai_successful_requests, ai_failed_requests,
     * retry_extra_attempts, provider_reported_total_tokens.
     */
    public function tenantPeriodAggregateSubquery(CarbonImmutable $startsAt, CarbonImmutable $endsAt): Builder
    {
        return AiRequestEvent::query()
            ->whereNotNull('business_id')
            ->whereBetween('created_at', [$startsAt, $endsAt])
            ->groupBy('business_id')
            ->selectRaw('business_id')
            ->selectRaw('COUNT(*) as ai_attempts')
            ->selectRaw("SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as ai_successful_requests", [
                AiRequestOutcome::Success->value,
            ])
            ->selectRaw("SUM(CASE WHEN outcome <> ? THEN 1 ELSE 0 END) as ai_failed_requests", [
                AiRequestOutcome::Success->value,
            ])
            ->selectRaw('SUM(CASE WHEN attempt_count > 1 THEN attempt_count - 1 ELSE 0 END) as retry_extra_attempts')
            ->selectRaw(
                "SUM(CASE WHEN token_usage_source = ? THEN COALESCE(total_tokens, 0) ELSE NULL END) as provider_reported_total_tokens",
                [AiTokenUsageSource::ProviderReported->value],
            );
    }

    /**
     * @param  Builder<\App\Domain\AI\Models\AiRequestEvent>  $query
     * @return array<string, mixed>
     */
    private function aggregateFromQuery(Builder $query): array
    {
        $totals = (clone $query)->toBase()->selectRaw('
            COUNT(*) as attempts,
            SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as successful_requests,
            SUM(CASE WHEN outcome <> ? THEN 1 ELSE 0 END) as failed_requests,
            SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as timeout_count,
            SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as rate_limited_count,
            SUM(CASE WHEN attempt_count > 1 THEN attempt_count - 1 ELSE 0 END) as retry_extra_attempts,
            SUM(CASE WHEN attempt_count > 1 THEN 1 ELSE 0 END) as requests_with_retries,
            SUM(CASE WHEN token_usage_source = ? THEN 1 ELSE 0 END) as requests_with_provider_reported_usage,
            SUM(CASE WHEN token_usage_source = ? OR token_usage_source IS NULL THEN 1 ELSE 0 END) as requests_with_unavailable_usage,
            SUM(CASE WHEN token_usage_source = ? THEN COALESCE(input_tokens, 0) ELSE NULL END) as input_tokens_sum,
            SUM(CASE WHEN token_usage_source = ? THEN COALESCE(output_tokens, 0) ELSE NULL END) as output_tokens_sum,
            SUM(CASE WHEN token_usage_source = ? THEN COALESCE(total_tokens, 0) ELSE NULL END) as total_tokens_sum
        ', [
            AiRequestOutcome::Success->value,
            AiRequestOutcome::Success->value,
            AiRequestOutcome::Timeout->value,
            AiRequestOutcome::RateLimited->value,
            AiTokenUsageSource::ProviderReported->value,
            AiTokenUsageSource::Unavailable->value,
            AiTokenUsageSource::ProviderReported->value,
            AiTokenUsageSource::ProviderReported->value,
            AiTokenUsageSource::ProviderReported->value,
        ])->first();

        $attempts = (int) ($totals->attempts ?? 0);
        $successful = (int) ($totals->successful_requests ?? 0);
        $failed = (int) ($totals->failed_requests ?? 0);
        $providerReportedCount = (int) ($totals->requests_with_provider_reported_usage ?? 0);

        $failuresByCategory = $this->emptyFailureCategories();
        if ($attempts > 0) {
            $rows = (clone $query)
                ->where('outcome', '!=', AiRequestOutcome::Success->value)
                ->selectRaw('outcome, COUNT(*) as aggregate_count')
                ->groupBy('outcome')
                ->pluck('aggregate_count', 'outcome');

            foreach ($rows as $outcome => $count) {
                $key = (string) $outcome;
                if (array_key_exists($key, $failuresByCategory)) {
                    $failuresByCategory[$key] = (int) $count;
                } else {
                    $failuresByCategory[$key] = (int) $count;
                }
            }
        }

        return [
            'telemetry_source' => 'ai_request_events',
            'attempts' => $attempts,
            'successful_requests' => $successful,
            'failed_requests' => $failed,
            'failures_by_category' => $failuresByCategory,
            'timeout_count' => (int) ($totals->timeout_count ?? 0),
            'rate_limited_count' => (int) ($totals->rate_limited_count ?? 0),
            'retry_extra_attempts' => (int) ($totals->retry_extra_attempts ?? 0),
            'requests_with_retries' => (int) ($totals->requests_with_retries ?? 0),
            'success_rate_percent' => $attempts > 0
                ? round(($successful / $attempts) * 100, 2)
                : null,
            'success_rate_denominator' => 'ai_request_attempts',
            'success_rate_definition' => 'successful_requests / attempts for finalized AiGateway::generate calls in the selected period. Distinct from persisted successful_ai_reply billing units and from WhatsApp outbound delivery.',
            'provider_token_usage' => [
                'unit' => 'provider_tokens',
                'not_billable' => true,
                'billing_note' => 'Provider token counts are operational telemetry only — not the tenant successful_ai_reply billing unit and not currency.',
                'requests_with_provider_reported_usage' => $providerReportedCount,
                'requests_with_unavailable_usage' => (int) ($totals->requests_with_unavailable_usage ?? 0),
                // Null when no provider-reported usage exists — do not present as measured zero.
                'input_tokens' => $providerReportedCount > 0 ? (int) ($totals->input_tokens_sum ?? 0) : null,
                'output_tokens' => $providerReportedCount > 0 ? (int) ($totals->output_tokens_sum ?? 0) : null,
                'total_tokens' => $providerReportedCount > 0 ? (int) ($totals->total_tokens_sum ?? 0) : null,
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyFailureCategories(): array
    {
        return [
            AiRequestOutcome::Timeout->value => 0,
            AiRequestOutcome::RateLimited->value => 0,
            AiRequestOutcome::ProviderError->value => 0,
            AiRequestOutcome::InvalidResponse->value => 0,
            AiRequestOutcome::Authentication->value => 0,
            AiRequestOutcome::Configuration->value => 0,
            AiRequestOutcome::ConnectionError->value => 0,
            AiRequestOutcome::Unknown->value => 0,
        ];
    }

    /**
     * @return array{recovered_turns: int, recovery_attempt_increments: int, still_failed_ai_error: int, available: bool, source: string, note: string}
     */
    private function recoveryMetricsForBusiness(
        int $businessId,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): array {
        $base = Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $businessId)
            ->where('messages.role', 'customer')
            ->whereBetween('messages.created_at', [$startsAt, $endsAt]);

        return $this->recoveryFromMessageQuery($base);
    }

    /**
     * @return array{recovered_turns: int, recovery_attempt_increments: int, still_failed_ai_error: int, available: bool, source: string, note: string}
     */
    private function recoveryMetricsPlatform(CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $base = Message::query()
            ->where('messages.role', 'customer')
            ->whereBetween('messages.created_at', [$startsAt, $endsAt]);

        return $this->recoveryFromMessageQuery($base);
    }

    /**
     * @param  Builder<\App\Domain\Conversations\Models\Message>  $query
     * @return array{recovered_turns: int, recovery_attempt_increments: int, still_failed_ai_error: int, available: bool, source: string, note: string}
     */
    private function recoveryFromMessageQuery(Builder $query): array
    {
        $recovered = (clone $query)
            ->where('messages.metadata->ai_recovered', true)
            ->count();

        $stillFailed = (clone $query)
            ->where('messages.metadata->ai_error', true)
            ->count();

        // Sum recorded WhatsApp recovery attempt counters when present.
        // SQLite/Postgres JSON numeric extraction differs; cast safely via selectRaw.
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            $sumExpression = "COALESCE(SUM(NULLIF(messages.metadata->>'ai_recovery_attempts', '')::int), 0)";
        } else {
            // SQLite json_extract returns text/number; COALESCE to 0 when absent.
            $sumExpression = 'COALESCE(SUM(CAST(json_extract(messages.metadata, \'$.ai_recovery_attempts\') AS INTEGER)), 0)';
        }

        $recoveryAttempts = (int) (clone $query)
            ->toBase()
            ->selectRaw("{$sumExpression} as aggregate_sum")
            ->value('aggregate_sum');

        return [
            'available' => true,
            'source' => 'messages.metadata',
            'recovered_turns' => $recovered,
            'recovery_attempt_increments' => $recoveryAttempts,
            'still_failed_ai_error' => $stillFailed,
            'note' => 'Recovery outcomes come from customer message metadata written by WhatsApp inbound recovery / ConversationManager. Distinct from gateway HTTP retries (attempt_count on ai_request_events). Outbound WhatsApp delivery failures are not AI-generation failures.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function definitions(): array
    {
        return [
            'attempts' => 'COUNT of ai_request_events in the selected period. One row per finalized AiGateway::generate() call.',
            'successful_requests' => 'ai_request_events.outcome = success. Gateway returned usable text — not necessarily a persisted assistant message or billable successful_ai_reply.',
            'failed_requests' => 'ai_request_events.outcome ≠ success, grouped by normalized AiRequestOutcome.',
            'retry_extra_attempts' => 'SUM(max(attempt_count - 1, 0)) — extra provider HTTP calls within a generate() chain. Does not double-count WhatsApp recovery re-invocations (those create separate events).',
            'timeout_count' => 'outcome = timeout.',
            'rate_limited_count' => 'outcome = rate_limited.',
            'provider_token_usage' => 'Sums only when token_usage_source = provider_reported. Unavailable usage is counted separately and never fabricated into token totals.',
            'success_rate' => 'successful_requests / attempts. Denominator is AI request attempts, not customer messages or WhatsApp deliveries.',
            'not_counted_as_ai_failure' => 'WhatsApp outbound delivery failures, webhook ingest failures, and billing ledger issues are excluded from AI-generation failure categories.',
        ];
    }
}
