<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationEvent;
use App\Domain\Conversations\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Platform-wide chatbot operational analytics for Super Admin.
 *
 * Does not use BusinessContext. Caller must enforce platform.admin authorization.
 * Aggregates never include message bodies or customer personal fields.
 */
class PlatformChatbotAnalyticsService
{
    public const PLATFORM_TIMEZONE = 'Asia/Colombo';

    public function __construct(
        private readonly AiGatewayReliabilityAnalytics $aiReliability,
    ) {}

    /**
     * @param  array{preset?: string|null, from?: string|null, to?: string|null}  $dateInput
     * @return array<string, mixed>
     */
    public function dashboard(array $dateInput = [], int $perPage = 20, ?CarbonImmutable $now = null): array
    {
        $range = AnalyticsDateRange::resolve($dateInput, self::PLATFORM_TIMEZONE, $now);
        $startsAt = $range['starts_at'];
        $endsAt = $range['ends_at'];

        $totalBusinesses = Business::query()->count();
        $activeChatbots = ChatbotSetting::query()
            ->where('status', ChatbotStatus::Active->value)
            ->count();
        $pausedChatbots = ChatbotSetting::query()
            ->where('status', ChatbotStatus::Paused->value)
            ->count();
        $configuredBusinessIds = ChatbotSetting::query()->distinct()->pluck('business_id');
        $unconfiguredChatbots = max(0, $totalBusinesses - $configuredBusinessIds->count());
        $aiReliability = $this->aiReliability->platformTotals($startsAt, $endsAt);

        return [
            'range' => $range,
            'totals' => [
                'total_businesses' => $totalBusinesses,
                'chatbots_active' => $activeChatbots,
                'chatbots_paused' => $pausedChatbots,
                'chatbots_unconfigured' => $unconfiguredChatbots,
                'connected_accounts_by_platform' => $this->connectedAccountsByPlatform(),
                'conversations_created' => Conversation::query()
                    ->whereBetween('created_at', [$startsAt, $endsAt])
                    ->count(),
                'successful_ai_replies' => $this->successfulAiReplyQuery()
                    ->whereBetween('messages.created_at', [$startsAt, $endsAt])
                    ->count(),
                'human_handovers' => ConversationEvent::query()
                    ->where('event_type', ConversationEventType::HandoverRequested->value)
                    ->whereBetween('created_at', [$startsAt, $endsAt])
                    ->count(),
                'webhook_processing_failures' => PlatformWebhookEvent::query()
                    ->where('status', 'failed')
                    ->whereBetween('received_at', [$startsAt, $endsAt])
                    ->count(),
            ],
            'ai_reliability' => $aiReliability,
            'tenants' => $this->paginateTenantRows($startsAt, $endsAt, $perPage),
            'recent_webhook_failures' => $this->recentWebhookFailures($startsAt, $endsAt),
            'metric_notes' => $this->metricNotes(),
        ];
    }

    /**
     * @return list<array{platform: string, label: string, connected_accounts: int}>
     */
    private function connectedAccountsByPlatform(): array
    {
        $counts = PlatformConnection::query()
            ->where('status', PlatformConnectionStatus::Connected->value)
            ->selectRaw('platform, COUNT(*) as connected_accounts')
            ->groupBy('platform')
            ->pluck('connected_accounts', 'platform');

        $rows = [];
        foreach (IntegrationRegistry::platforms() as $platform) {
            /** @var PlatformIdentifier $id */
            $id = $platform['id'];
            $rows[] = [
                'platform' => $id->value,
                'label' => $platform['label'],
                'connected_accounts' => (int) ($counts[$id->value] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * @return LengthAwarePaginator<int, object>
     */
    private function paginateTenantRows(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        int $perPage,
    ): LengthAwarePaginator {
        $perPage = max(1, min(50, $perPage));

        $conversationsSub = Conversation::query()
            ->selectRaw('business_id, COUNT(*) as conversations_in_period')
            ->whereBetween('created_at', [$startsAt, $endsAt])
            ->groupBy('business_id');

        $handoversSub = ConversationEvent::query()
            ->selectRaw('business_id, COUNT(*) as handovers_in_period')
            ->where('event_type', ConversationEventType::HandoverRequested->value)
            ->whereBetween('created_at', [$startsAt, $endsAt])
            ->groupBy('business_id');

        $aiRepliesSub = Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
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
            ->selectRaw('conversations.business_id as business_id, COUNT(*) as successful_ai_replies')
            ->groupBy('conversations.business_id');

        $connectedSub = PlatformConnection::query()
            ->selectRaw('business_id, COUNT(*) as connected_platform_count')
            ->where('status', PlatformConnectionStatus::Connected->value)
            ->groupBy('business_id');

        $warningSub = PlatformWebhookEvent::query()
            ->selectRaw('business_id, COUNT(*) as recent_processing_warnings')
            ->where('status', 'failed')
            ->whereBetween('received_at', [$startsAt, $endsAt])
            ->groupBy('business_id');

        $aiReliabilitySub = $this->aiReliability->tenantPeriodAggregateSubquery($startsAt, $endsAt);

        return Business::query()
            ->from('businesses')
            ->leftJoin('chatbot_settings', 'chatbot_settings.business_id', '=', 'businesses.id')
            ->leftJoinSub($conversationsSub, 'conv_period', 'conv_period.business_id', '=', 'businesses.id')
            ->leftJoinSub($handoversSub, 'handover_period', 'handover_period.business_id', '=', 'businesses.id')
            ->leftJoinSub($aiRepliesSub, 'ai_period', 'ai_period.business_id', '=', 'businesses.id')
            ->leftJoinSub($connectedSub, 'conn_counts', 'conn_counts.business_id', '=', 'businesses.id')
            ->leftJoinSub($warningSub, 'warn_period', 'warn_period.business_id', '=', 'businesses.id')
            ->leftJoinSub($aiReliabilitySub, 'ai_rel', 'ai_rel.business_id', '=', 'businesses.id')
            ->orderBy('businesses.name')
            ->orderBy('businesses.id')
            ->select([
                'businesses.id',
                'businesses.name',
                'businesses.slug',
                'businesses.is_active',
                'chatbot_settings.status as chatbot_status',
                DB::raw('COALESCE(conv_period.conversations_in_period, 0) as conversations_in_period'),
                DB::raw('COALESCE(handover_period.handovers_in_period, 0) as handovers_in_period'),
                DB::raw('COALESCE(ai_period.successful_ai_replies, 0) as successful_ai_replies'),
                DB::raw('COALESCE(conn_counts.connected_platform_count, 0) as connected_platform_count'),
                DB::raw('COALESCE(warn_period.recent_processing_warnings, 0) as recent_processing_warnings'),
                DB::raw('COALESCE(ai_rel.ai_attempts, 0) as ai_attempts'),
                DB::raw('COALESCE(ai_rel.ai_successful_requests, 0) as ai_successful_requests'),
                DB::raw('COALESCE(ai_rel.ai_failed_requests, 0) as ai_failed_requests'),
                DB::raw('COALESCE(ai_rel.retry_extra_attempts, 0) as ai_retry_extra_attempts'),
                DB::raw('ai_rel.provider_reported_total_tokens as provider_reported_total_tokens'),
            ])
            ->paginate($perPage)
            ->withQueryString()
            ->through(function ($row): array {
                $status = $row->chatbot_status;
                $statusLabel = match ($status) {
                    ChatbotStatus::Active->value => ChatbotStatus::Active->label(),
                    ChatbotStatus::Paused->value => ChatbotStatus::Paused->label(),
                    default => 'Not configured',
                };

                $providerTokens = $row->provider_reported_total_tokens;

                return [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'slug' => (string) $row->slug,
                    'is_active' => (bool) $row->is_active,
                    'chatbot_status' => $status ?: 'not_configured',
                    'chatbot_status_label' => $statusLabel,
                    'connected_platform_count' => (int) $row->connected_platform_count,
                    'conversations_in_period' => (int) $row->conversations_in_period,
                    'successful_ai_replies' => (int) $row->successful_ai_replies,
                    'handovers_in_period' => (int) $row->handovers_in_period,
                    'recent_processing_warnings' => (int) $row->recent_processing_warnings,
                    'ai_attempts' => (int) $row->ai_attempts,
                    'ai_successful_requests' => (int) $row->ai_successful_requests,
                    'ai_failed_requests' => (int) $row->ai_failed_requests,
                    'ai_retry_extra_attempts' => (int) $row->ai_retry_extra_attempts,
                    // Null when the tenant has no provider-reported token rows (do not fabricate 0 as measured).
                    'provider_reported_total_tokens' => $providerTokens === null ? null : (int) $providerTokens,
                ];
            });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentWebhookFailures(
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
        int $limit = 15,
    ): array {
        return PlatformWebhookEvent::query()
            ->where('status', 'failed')
            ->whereBetween('received_at', [$startsAt, $endsAt])
            ->orderByDesc('received_at')
            ->limit($limit)
            ->get(['id', 'business_id', 'platform', 'status', 'error_message', 'received_at'])
            ->map(static function (PlatformWebhookEvent $event): array {
                return [
                    'id' => $event->id,
                    'business_id' => $event->business_id,
                    'platform' => $event->platform instanceof \BackedEnum
                        ? $event->platform->value
                        : (string) $event->platform,
                    'status' => $event->status,
                    'error_message' => $event->error_message,
                    'received_at' => $event->received_at?->toIso8601String(),
                ];
            })
            ->all();
    }

    private function successfulAiReplyQuery(): Builder
    {
        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('messages.role', 'assistant')
            ->where('messages.visibility', MessageVisibility::Customer->value)
            ->where('messages.metadata->outcome', 'success')
            ->where(function (Builder $query) {
                $query->whereNull('messages.metadata->ai_suppressed')
                    ->orWhere('messages.metadata->ai_suppressed', false)
                    ->orWhere('messages.metadata->ai_suppressed', 'false')
                    ->orWhere('messages.metadata->ai_suppressed', 0);
            });
    }

    /**
     * @return array<string, string>
     */
    private function metricNotes(): array
    {
        return [
            'timezone' => 'Platform analytics use Asia/Colombo boundaries (Sellora default). Tenant dashboards use each business timezone.',
            'chatbots_active' => 'chatbot_settings.status = active. Active does not imply a connected platform.',
            'chatbots_paused' => 'chatbot_settings.status = paused.',
            'chatbots_unconfigured' => 'Businesses with no chatbot_settings row.',
            'connected_accounts' => 'platform_connections.status = connected (successful connection semantics).',
            'ai_reliability' => 'Platform AI gateway reliability from ai_request_events. Separate from successful_ai_reply billing. Provider tokens are operational only.',
            'privacy' => 'Platform views never include message bodies, customer names, phones, or credentials.',
        ];
    }
}
