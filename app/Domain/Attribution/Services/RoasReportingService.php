<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Models\MetaAdInsightDay;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Joins synchronized Meta spend with observed order attribution.
 *
 * ROAS = observed attributed confirmed revenue / synchronized spend.
 * Missing spend is never treated as 0. Refunds/cancellations are not modelled
 * in Task 32 (orders stay confirmed); documented as unavailable.
 */
class RoasReportingService
{
    public function __construct(
        private readonly ConversationAttributionService $attributions,
        private readonly MetaMarketingConnectionService $connections,
    ) {}

    /**
     * @param  array{from?: string|null, to?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function report(Business $business, array $filters = [], ?CarbonImmutable $now = null): array
    {
        $attribution = $this->attributions->revenueBySource($business, $filters, $now);
        $range = $attribution['range'];
        $connection = $this->connections->forBusiness($business);

        $spendBlock = $this->spendSummary(
            $business,
            $connection,
            $range['from_date'],
            $range['to_date'],
        );

        $observedRevenue = (string) $attribution['observed_revenue_total'];
        $roas = $this->calculateRoas($observedRevenue, $spendBlock['spend_total'] ?? null, $spendBlock['available']);

        return [
            'range' => $range,
            'currency' => $business->currency ?: 'LKR',
            'attribution' => $attribution,
            'spend' => $spendBlock,
            'roas' => $roas,
            'notes' => [
                'Observed revenue uses confirmed orders linked via conversation attribution only.',
                'Inferred attribution revenue is excluded from ROAS numerator.',
                'Order cancellations/refunds are not implemented in Task 32; ROAS does not subtract refunds.',
                'Missing Meta spend never becomes 0.00 for ROAS.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function spendSummary(
        Business $business,
        ?MetaMarketingConnection $connection,
        string $fromDate,
        string $toDate,
    ): array {
        if ($connection === null || $connection->status === 'disconnected') {
            return [
                'available' => false,
                'reason' => 'Meta Marketing API is not connected for this business.',
                'spend_total' => null,
                'insight_days' => 0,
                'last_sync_at' => null,
            ];
        }

        if ($connection->last_sync_at === null) {
            return [
                'available' => false,
                'reason' => 'Meta spend has not been synchronized yet.',
                'spend_total' => null,
                'insight_days' => 0,
                'last_sync_at' => null,
                'connection_status' => $connection->status,
                'last_error' => $connection->last_error,
            ];
        }

        $rows = MetaAdInsightDay::query()
            ->where('business_id', $business->id)
            ->whereDate('insight_date', '>=', $fromDate)
            ->whereDate('insight_date', '<=', $toDate)
            ->whereNotNull('spend')
            ->get(['spend']);

        if ($rows->isEmpty()) {
            // Distinguish "synced but no rows/spend in range" from fabricated zero.
            $anyRows = MetaAdInsightDay::query()
                ->where('business_id', $business->id)
                ->whereDate('insight_date', '>=', $fromDate)
                ->whereDate('insight_date', '<=', $toDate)
                ->exists();

            return [
                'available' => false,
                'reason' => $anyRows
                    ? 'Insight rows exist for this range but spend values were not provided by Meta.'
                    : 'No synchronized insight rows for this date range.',
                'spend_total' => null,
                'insight_days' => 0,
                'last_sync_at' => $connection->last_sync_at?->toIso8601String(),
                'connection_status' => $connection->status,
                'last_error' => $connection->last_error,
            ];
        }

        $total = Money::zero();
        foreach ($rows as $row) {
            $total = Money::add($total, (string) $row->spend);
        }

        return [
            'available' => true,
            'reason' => null,
            'spend_total' => $total,
            'insight_days' => $rows->count(),
            'last_sync_at' => $connection->last_sync_at?->toIso8601String(),
            'connection_status' => $connection->status,
            'source' => 'meta_ad_insight_days.spend (Marketing API)',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function calculateRoas(string $observedRevenue, ?string $spendTotal, bool $spendAvailable): array
    {
        if (! $spendAvailable || $spendTotal === null) {
            return [
                'available' => false,
                'value' => null,
                'reason' => 'ROAS unavailable because synchronized spend is incomplete.',
                'numerator_revenue' => $observedRevenue,
                'denominator_spend' => null,
            ];
        }

        $spend = BigDecimal::of($spendTotal);
        if ($spend->isZero()) {
            return [
                'available' => false,
                'value' => null,
                'reason' => 'ROAS undefined when synchronized spend is exactly 0.00 for the range.',
                'numerator_revenue' => $observedRevenue,
                'denominator_spend' => $spendTotal,
            ];
        }

        $value = BigDecimal::of($observedRevenue)
            ->dividedBy($spend, 4, RoundingMode::HalfUp);

        return [
            'available' => true,
            'value' => (string) $value,
            'reason' => null,
            'numerator_revenue' => $observedRevenue,
            'denominator_spend' => $spendTotal,
            'formula' => 'observed_attributed_confirmed_revenue / synchronized_ad_spend',
        ];
    }
}
