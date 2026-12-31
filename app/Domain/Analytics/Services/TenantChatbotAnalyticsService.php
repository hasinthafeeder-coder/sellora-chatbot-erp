<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationEvent;
use App\Domain\Conversations\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tenant-scoped chatbot operational analytics.
 *
 * Authorization remains the caller's responsibility (BusinessContext + policies).
 * This service only aggregates rows already scoped to the given business.
 */
class TenantChatbotAnalyticsService
{
    public function __construct(
        private readonly AiUsageBillingService $billing,
        private readonly ChatbotControlCenterService $controlCenter,
        private readonly AiGatewayReliabilityAnalytics $aiReliability,
    ) {}

    /**
     * @param  array{preset?: string|null, from?: string|null, to?: string|null}  $dateInput
     * @return array<string, mixed>
     */
    public function dashboardForBusiness(Business $business, array $dateInput = [], ?CarbonImmutable $now = null): array
    {
        $timezone = $business->timezone ?: 'Asia/Colombo';
        $range = AnalyticsDateRange::resolve($dateInput, $timezone, $now);
        $overview = $this->controlCenter->overviewForBusiness($business);

        return [
            'range' => $range,
            'chatbot' => [
                'status' => $overview['chatbot_status'],
                'status_label' => $overview['chatbot_status_label'],
            ],
            'period' => $this->periodMetrics($business, $range['starts_at'], $range['ends_at']),
            'ai_reliability' => $this->aiReliability->forBusiness(
                (int) $business->id,
                $range['starts_at'],
                $range['ends_at'],
            ),
            'current' => $this->currentStateMetrics($business),
            'platforms' => $overview['platforms'],
            'webhook_failures' => $this->recentWebhookFailures($business, $range['starts_at'], $range['ends_at']),
            'billing' => $this->billing->tenantUsageOverview($business),
            'metric_notes' => $this->metricNotes(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function periodMetrics(Business $business, CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $businessId = (int) $business->id;

        return [
            'conversations_created' => Conversation::query()
                ->where('business_id', $businessId)
                ->whereBetween('created_at', [$startsAt, $endsAt])
                ->count(),
            'human_handovers' => ConversationEvent::query()
                ->where('business_id', $businessId)
                ->where('event_type', ConversationEventType::HandoverRequested->value)
                ->whereBetween('created_at', [$startsAt, $endsAt])
                ->count(),
            'successful_ai_replies' => $this->messageCountQuery($businessId)
                ->where('messages.role', 'assistant')
                ->where('messages.visibility', MessageVisibility::Customer->value)
                ->where('messages.metadata->outcome', 'success')
                ->where(function (Builder $query) {
                    $query->whereNull('messages.metadata->ai_suppressed')
                        ->orWhere('messages.metadata->ai_suppressed', false)
                        ->orWhere('messages.metadata->ai_suppressed', 'false')
                        ->orWhere('messages.metadata->ai_suppressed', 0);
                })
                ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                ->count(),
            'ai_handled_conversations' => (int) $this->messageCountQuery($businessId)
                ->where('messages.role', 'assistant')
                ->where('messages.visibility', MessageVisibility::Customer->value)
                ->where('messages.metadata->outcome', 'success')
                ->where(function (Builder $query) {
                    $query->whereNull('messages.metadata->ai_suppressed')
                        ->orWhere('messages.metadata->ai_suppressed', false)
                        ->orWhere('messages.metadata->ai_suppressed', 'false')
                        ->orWhere('messages.metadata->ai_suppressed', 0);
                })
                ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                ->toBase()
                ->selectRaw('COUNT(DISTINCT messages.conversation_id) as aggregate_count')
                ->value('aggregate_count'),
            'customer_inbound_messages' => $this->messageCountQuery($businessId)
                ->where('messages.role', 'customer')
                ->where('messages.visibility', MessageVisibility::Customer->value)
                ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                ->count(),
            'human_agent_replies' => $this->messageCountQuery($businessId)
                ->where('messages.role', 'human')
                ->where('messages.visibility', MessageVisibility::Customer->value)
                ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                ->count(),
            'unsupported_inbound' => $this->messageCountQuery($businessId)
                ->where('messages.role', 'system')
                ->where('messages.visibility', MessageVisibility::Internal->value)
                ->whereNotNull('messages.metadata->unsupported_inbound_type')
                ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                ->count(),
            'ai_processing_failures' => $this->messageCountQuery($businessId)
                ->where('messages.role', 'customer')
                ->where('messages.metadata->ai_error', true)
                ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                ->count(),
            'webhook_processing_failures' => PlatformWebhookEvent::query()
                ->where('business_id', $businessId)
                ->where('status', 'failed')
                ->whereBetween('received_at', [$startsAt, $endsAt])
                ->count(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function currentStateMetrics(Business $business): array
    {
        $base = Conversation::query()->where('business_id', $business->id);

        return [
            'awaiting_human' => (clone $base)->where(function (Builder $inner): void {
                $inner->where('needs_human', true)
                    ->orWhereNotNull('missed_while_paused_at');
            })->count(),
            'active_conversations' => (clone $base)
                ->where('status', '!=', ConversationStatus::Resolved->value)
                ->count(),
            'resolved_conversations' => (clone $base)
                ->where('status', ConversationStatus::Resolved->value)
                ->count(),
            'ai_handling' => (clone $base)
                ->where('status', ConversationStatus::AiHandling->value)
                ->count(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentWebhookFailures(
        Business $business,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        int $limit = 10,
    ): array {
        return PlatformWebhookEvent::query()
            ->where('business_id', $business->id)
            ->where('status', 'failed')
            ->whereBetween('received_at', [$startsAt, $endsAt])
            ->orderByDesc('received_at')
            ->limit($limit)
            ->get(['id', 'platform', 'status', 'error_message', 'received_at', 'processed_at'])
            ->map(static function (PlatformWebhookEvent $event): array {
                return [
                    'id' => $event->id,
                    'platform' => $event->platform instanceof \BackedEnum
                        ? $event->platform->value
                        : (string) $event->platform,
                    'status' => $event->status,
                    // Safe operational text only — never payload/headers/customer content.
                    'error_message' => $event->error_message,
                    'received_at' => $event->received_at?->toIso8601String(),
                    'processed_at' => $event->processed_at?->toIso8601String(),
                ];
            })
            ->all();
    }

    private function messageCountQuery(int $businessId): Builder
    {
        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $businessId);
    }

    /**
     * @return array<string, string>
     */
    private function metricNotes(): array
    {
        return [
            'conversations_created' => 'Period event: conversations rows created_at within the selected range.',
            'awaiting_human' => 'Current-state snapshot: needs_human = true, or a customer message is still waiting after it arrived while the chatbot was paused or not activated (not filtered by period).',
            'active_conversations' => 'Current-state snapshot: status is not resolved.',
            'resolved_conversations' => 'Current-state snapshot: status = resolved.',
            'human_handovers' => 'Period event: conversation_events.event_type = handover_requested. Retries that stay in needs_human/assigned do not insert a second event.',
            'successful_ai_replies' => 'Period event: customer-visible assistant messages with metadata.outcome = success (aligned with billing eligibility semantics; unit pending commercial approval).',
            'ai_handled_conversations' => 'Period event: distinct conversations with at least one successful AI reply in the range. Not additive with successful_ai_replies.',
            'customer_inbound_messages' => 'Period event: role=customer and visibility=customer. Delivery-status webhooks are not messages.',
            'human_agent_replies' => 'Period event: role=human and visibility=customer. Internal notes are excluded.',
            'unsupported_inbound' => 'Period event: internal system messages recording unsupported_inbound_type.',
            'ai_processing_failures' => 'Period event: customer messages marked metadata.ai_error after provider failure. Complementary to ai_reliability failed_requests (gateway events); recovered turns clear ai_error.',
            'ai_reliability' => 'Period AI gateway reliability from ai_request_events. Distinct from successful_ai_reply billing and from WhatsApp outbound delivery. Provider tokens are not billable units.',
            'webhook_processing_failures' => 'Period event: platform_webhook_events with status=failed (deduped rows; duplicates do not create new events).',
            'billing' => 'Calendar-month billing period via AiUsageBillingService — not the analytics date filter. Charges are estimates; successful_ai_reply unit pending approval.',
        ];
    }
}
