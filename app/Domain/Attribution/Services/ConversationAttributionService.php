<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Models\ConversationAttribution;
use App\Domain\Attribution\Models\MetaPageLead;
use App\Domain\Attribution\Models\OrderAttribution;
use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use App\Domain\Reports\Support\BusinessDateRange;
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
    public function __construct(
        private readonly MetaPageLeadService $leads,
    ) {}

    /**
     * Persist WhatsApp Cloud API referral payload when present.
     *
     * @param  array<string, mixed>  $referral
     */
    public function captureWhatsAppReferral(Conversation $conversation, array $referral): ?ConversationAttribution
    {
        if ($referral === []) {
            return $this->existingForConversation($conversation);
        }

        $sourceType = isset($referral['source_type']) ? (string) $referral['source_type'] : null;
        $sourceId = isset($referral['source_id']) ? (string) $referral['source_id'] : null;
        $ctwaClid = isset($referral['ctwa_clid']) ? (string) $referral['ctwa_clid'] : null;
        $headline = isset($referral['headline']) ? mb_substr((string) $referral['headline'], 0, 500) : null;

        if ($sourceType === null && $sourceId === null && $ctwaClid === null) {
            return $this->existingForConversation($conversation);
        }

        $quality = ($sourceId !== null || $ctwaClid !== null) ? 'observed' : 'partial';

        $attribution = $this->firstTouch($conversation, [
            'platform' => 'whatsapp',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'ctwa_clid' => $ctwaClid,
            'campaign_id' => isset($referral['campaign_id']) ? (string) $referral['campaign_id'] : null,
            'adset_id' => isset($referral['adset_id']) ? (string) $referral['adset_id'] : null,
            'ad_id' => isset($referral['ad_id']) ? (string) $referral['ad_id'] : $sourceId,
            'headline' => $headline,
            'raw_referral' => $referral,
            'observation_quality' => $quality,
        ]);

        $this->leads->attachMatchingLeadsToConversation($conversation);

        return $attribution?->fresh() ?? $attribution;
    }

    /**
     * Persist Messenger / Instagram ads or m.me / ig.me referral data.
     *
     * @param  array<string, mixed>  $referral
     */
    public function capturePageReferral(Conversation $conversation, array $referral): ?ConversationAttribution
    {
        if ($referral === []) {
            return $this->existingForConversation($conversation);
        }

        $source = isset($referral['source']) ? (string) $referral['source'] : null;
        $adId = isset($referral['ad_id']) ? (string) $referral['ad_id'] : null;
        $ref = isset($referral['ref']) ? (string) $referral['ref'] : null;
        $adsContext = is_array($referral['ads_context_data'] ?? null) ? $referral['ads_context_data'] : [];
        $headline = isset($adsContext['ad_title']) ? mb_substr((string) $adsContext['ad_title'], 0, 500) : null;
        $postId = isset($adsContext['post_id']) ? (string) $adsContext['post_id'] : null;

        if ($source === null && $adId === null && $ref === null && $adsContext === []) {
            return $this->existingForConversation($conversation);
        }

        $quality = ($adId !== null || $source === 'ADS') ? 'observed' : 'partial';
        $platform = is_string($conversation->channel) && $conversation->channel !== ''
            ? $conversation->channel
            : 'facebook_messenger';

        $attribution = $this->firstTouch($conversation, [
            'platform' => $platform,
            'source_type' => $source,
            'source_id' => $adId ?? $postId ?? $ref,
            'ctwa_clid' => null,
            'campaign_id' => null,
            'adset_id' => null,
            'ad_id' => $adId,
            'headline' => $headline,
            'raw_referral' => $referral,
            'observation_quality' => $quality,
        ]);

        $this->leads->attachMatchingLeadsToConversation($conversation);

        return $attribution?->fresh() ?? $attribution;
    }

    public function attachLeadsIfPresent(Conversation $conversation): void
    {
        $this->leads->attachMatchingLeadsToConversation($conversation);
    }

    /**
     * Copy a retrieved Instant Form lead onto the conversation's first-touch row.
     */
    public function attachLead(Conversation $conversation, MetaPageLead $lead): ?ConversationAttribution
    {
        if ((int) $conversation->business_id !== (int) $lead->business_id) {
            return $this->existingForConversation($conversation);
        }

        $existing = $this->existingForConversation($conversation);

        if ($existing !== null) {
            if ($existing->leadgen_id === null) {
                $existing->forceFill([
                    'leadgen_id' => $lead->leadgen_id,
                    'form_id' => $lead->form_id,
                    'adgroup_id' => $lead->adgroup_id ?? $existing->adgroup_id,
                    'ad_id' => $existing->ad_id ?? $lead->ad_id,
                ])->save();
            }

            if ($lead->conversation_id === null) {
                $lead->forceFill(['conversation_id' => $conversation->id])->save();
            }

            return $existing->fresh();
        }

        $attribution = ConversationAttribution::query()->create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'platform' => 'lead_ads',
            'source_type' => 'lead_form',
            'source_id' => $lead->ad_id,
            'ctwa_clid' => null,
            'leadgen_id' => $lead->leadgen_id,
            'form_id' => $lead->form_id,
            'ad_id' => $lead->ad_id,
            'adgroup_id' => $lead->adgroup_id,
            'headline' => null,
            'raw_referral' => [
                'leadgen_id' => $lead->leadgen_id,
                'form_id' => $lead->form_id,
                'ad_id' => $lead->ad_id,
                'adgroup_id' => $lead->adgroup_id,
                'page_id' => $lead->page_id,
            ],
            'observation_quality' => 'observed',
            'observed_at' => $lead->lead_created_at ?? now(),
        ]);

        $lead->forceFill(['conversation_id' => $conversation->id])->save();

        return $attribution;
    }

    /**
     * Link an order to the conversation's observed attribution when available.
     */
    public function linkOrder(Business $business, Order $order): ?OrderAttribution
    {
        if ((int) $order->business_id !== (int) $business->id) {
            return null;
        }

        $existing = OrderAttribution::query()
            ->where('order_id', $order->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        if ($order->conversation_id !== null) {
            $conversation = Conversation::query()
                ->where('business_id', $business->id)
                ->whereKey($order->conversation_id)
                ->first();

            if ($conversation !== null) {
                $this->leads->attachMatchingLeadsToConversation($conversation, $order->customer_phone);
            }
        } else {
            $this->leads->attachMatchingLeadsToOrderPhone($business, $order);
        }

        $conversationId = $order->conversation_id;
        if ($conversationId === null && filled($order->customer_phone)) {
            $matchedLead = $this->leads->findLeadForPhone($business, (string) $order->customer_phone);
            $conversationId = $matchedLead?->conversation_id;
        }

        if ($conversationId === null) {
            return null;
        }

        $attribution = ConversationAttribution::query()
            ->where('business_id', $business->id)
            ->where('conversation_id', $conversationId)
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
        $range = BusinessDateRange::resolve($business, $filters, $now);
        $timezone = $range['timezone'];
        $from = $range['starts_at'];
        $to = $range['ends_at'];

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
                'from_date' => $range['from_date'],
                'to_date' => $range['to_date'],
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

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function firstTouch(Conversation $conversation, array $attributes): ?ConversationAttribution
    {
        $existing = $this->existingForConversation($conversation);

        if ($existing !== null) {
            return $existing;
        }

        return ConversationAttribution::query()->create(array_merge($attributes, [
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'observed_at' => now(),
        ]));
    }

    private function existingForConversation(Conversation $conversation): ?ConversationAttribution
    {
        return ConversationAttribution::query()
            ->where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->orderBy('id')
            ->first();
    }
}
