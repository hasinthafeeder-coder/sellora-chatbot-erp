<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Models\ConversationAttribution;
use App\Domain\Attribution\Models\OrderAttribution;
use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Captures observed Meta referral identifiers and links them to orders.
 *
 * Distinguishes observed vs inferred links. Does not fabricate campaign spend,
 * ROAS, or ad metadata that was not synchronized from Marketing API.
 */
class ConversationAttributionService
{
    /**
     * Persist WhatsApp Cloud API referral payload when present.
     *
     * @param  array<string, mixed>  $referral
     */
    public function captureWhatsAppReferral(Conversation $conversation, array $referral): ?ConversationAttribution
    {
        if ($referral === []) {
            return null;
        }

        $sourceType = isset($referral['source_type']) ? (string) $referral['source_type'] : null;
        $sourceId = isset($referral['source_id']) ? (string) $referral['source_id'] : null;
        $ctwaClid = isset($referral['ctwa_clid']) ? (string) $referral['ctwa_clid'] : null;
        $headline = isset($referral['headline']) ? mb_substr((string) $referral['headline'], 0, 500) : null;

        if ($sourceType === null && $sourceId === null && $ctwaClid === null) {
            return null;
        }

        $quality = ($sourceId !== null || $ctwaClid !== null) ? 'observed' : 'partial';

        // Prefer first observed referral for the conversation (first-touch).
        $existing = ConversationAttribution::query()
            ->where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return ConversationAttribution::query()->create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'platform' => 'whatsapp',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'ctwa_clid' => $ctwaClid,
            'campaign_id' => isset($referral['campaign_id']) ? (string) $referral['campaign_id'] : null,
            'adset_id' => isset($referral['adset_id']) ? (string) $referral['adset_id'] : null,
            'ad_id' => isset($referral['ad_id']) ? (string) $referral['ad_id'] : null,
            'headline' => $headline,
            'raw_referral' => $referral,
            'observation_quality' => $quality,
            'observed_at' => now(),
        ]);
    }

    /**
     * Link an order to the conversation's observed attribution when available.
     */
    public function linkOrder(Business $business, Order $order): ?OrderAttribution
    {
        if ((int) $order->business_id !== (int) $business->id) {
            return null;
        }

        if ($order->conversation_id === null) {
            return null;
        }

        $existing = OrderAttribution::query()
            ->where('order_id', $order->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $attribution = ConversationAttribution::query()
            ->where('business_id', $business->id)
            ->where('conversation_id', $order->conversation_id)
            ->orderBy('id')
            ->first();

        if ($attribution === null) {
            return null;
        }

        $linkQuality = $attribution->observation_quality === 'observed' ? 'observed' : 'inferred';

        return OrderAttribution::query()->create([
            'business_id' => $business->id,
            'order_id' => $order->id,
            'conversation_attribution_id' => $attribution->id,
            'link_quality' => $linkQuality,
            'linked_at' => now(),
        ]);
    }

    /**
     * @param  array{from?: string|null, to?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function revenueBySource(Business $business, array $filters = [], ?CarbonImmutable $now = null): array
    {
        $timezone = $business->timezone ?: 'Asia/Colombo';
        $now ??= CarbonImmutable::now($timezone);
        $from = filled($filters['from'] ?? null)
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $filters['from'], $timezone)->startOfDay()
            : $now->startOfMonth();
        $to = filled($filters['to'] ?? null)
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $filters['to'], $timezone)->endOfDay()
            : $now->endOfDay();

        $rows = DB::table('order_attributions')
            ->join('orders', 'orders.id', '=', 'order_attributions.order_id')
            ->join('conversation_attributions', 'conversation_attributions.id', '=', 'order_attributions.conversation_attribution_id')
            ->where('order_attributions.business_id', $business->id)
            ->where('orders.status', OrderStatus::Confirmed->value)
            ->whereBetween('orders.confirmed_at', [$from, $to])
            ->groupBy(
                'conversation_attributions.source_id',
                'conversation_attributions.source_type',
                'order_attributions.link_quality',
            )
            ->orderByDesc(DB::raw('count(*)'))
            ->get([
                'conversation_attributions.source_id',
                'conversation_attributions.source_type',
                'order_attributions.link_quality',
                DB::raw('count(*) as order_count'),
                DB::raw('sum(orders.total) as revenue_total'),
            ]);

        $items = [];
        $observedRevenue = Money::zero();
        $inferredRevenue = Money::zero();

        foreach ($rows as $row) {
            $revenue = Money::of((string) ($row->revenue_total ?? '0'), 'Attribution revenue');
            $items[] = [
                'source_id' => $row->source_id,
                'source_type' => $row->source_type,
                'link_quality' => $row->link_quality,
                'order_count' => (int) $row->order_count,
                'revenue_total' => $revenue,
            ];

            if ($row->link_quality === 'observed') {
                $observedRevenue = Money::add($observedRevenue, $revenue);
            } else {
                $inferredRevenue = Money::add($inferredRevenue, $revenue);
            }
        }

        return [
            'range' => [
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'timezone' => $timezone,
            ],
            'items' => $items,
            'observed_revenue_total' => $observedRevenue,
            'inferred_revenue_total' => $inferredRevenue,
            'ad_spend' => [
                'available' => false,
                'reason' => 'Meta Marketing API spend sync is not configured; ROAS is not calculated.',
            ],
            'currency' => $business->currency ?: 'LKR',
        ];
    }
}
