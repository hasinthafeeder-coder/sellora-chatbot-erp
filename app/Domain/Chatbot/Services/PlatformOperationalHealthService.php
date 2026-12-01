<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Evidence-based platform and chatbot setup health for Control Center.
 *
 * A connection row alone is never treated as operational. Metrics that cannot
 * be derived from persisted evidence are returned as null / unavailable.
 */
class PlatformOperationalHealthService
{
    private const RECENT_FAILURE_DAYS = 7;

    /**
     * @param  Collection<int, PlatformConnection>  $connections
     * @return array{
     *     setup_items: list<array{id: string, label: string, done: bool, next_action: ?string}>,
     *     incomplete_setup: bool,
     *     next_actions: list<string>,
     *     recent_webhook_failures: int,
     *     recent_ai_failures: int,
     *     recent_ai_recoveries: int,
     *     connection_health: array<int, array<string, mixed>>
     * }
     */
    public function forBusiness(Business $business, Collection $connections): array
    {
        $since = CarbonImmutable::now('UTC')->subDays(self::RECENT_FAILURE_DAYS);
        $connectionIds = $connections->pluck('id')->map(fn ($id) => (int) $id)->all();

        $inboundByConnection = $this->lastInboundByConnection($business, $connectionIds);
        $acceptedByConnection = $this->lastProviderAcceptedByConnection($business, $connectionIds);
        $deliveredByConnection = $this->lastDeliveredByConnection($business, $connectionIds);
        $outboundFailuresByConnection = $this->recentOutboundFailuresByConnection($business, $connectionIds, $since);
        $webhookFailuresByConnection = $this->recentWebhookFailuresByConnection($business, $connectionIds, $since);

        $healthById = [];
        foreach ($connections as $connection) {
            $id = (int) $connection->id;
            $healthById[$id] = $this->buildConnectionHealth(
                $connection,
                $inboundByConnection[$id] ?? null,
                $acceptedByConnection[$id] ?? null,
                $deliveredByConnection[$id] ?? null,
                $webhookFailuresByConnection[$id] ?? 0,
                $outboundFailuresByConnection[$id] ?? 0,
            );
        }

        $setupItems = $this->setupChecklist($business, $connections, $healthById);
        $nextActions = [];
        foreach ($setupItems as $item) {
            if (! $item['done'] && filled($item['next_action'])) {
                $nextActions[] = $item['next_action'];
            }
        }
        foreach ($healthById as $row) {
            foreach ($row['next_actions'] as $action) {
                if (! in_array($action, $nextActions, true)) {
                    $nextActions[] = $action;
                }
            }
        }

        return [
            'setup_items' => $setupItems,
            'incomplete_setup' => collect($setupItems)->contains(fn (array $item) => ! $item['done']),
            'next_actions' => array_values($nextActions),
            'recent_webhook_failures' => PlatformWebhookEvent::query()
                ->where('business_id', $business->id)
                ->where('status', 'failed')
                ->where('received_at', '>=', $since)
                ->count(),
            'recent_ai_failures' => AiRequestEvent::query()
                ->where('business_id', $business->id)
                ->where('outcome', '!=', 'success')
                ->where('created_at', '>=', $since)
                ->count(),
            'recent_ai_recoveries' => (int) Message::query()
                ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
                ->where('conversations.business_id', $business->id)
                ->where('messages.role', 'assistant')
                ->where(function ($query) {
                    $query->where('messages.metadata->ai_recovered', true)
                        ->orWhere('messages.metadata->ai_recovered', 'true')
                        ->orWhere('messages.metadata->ai_recovered', 1);
                })
                ->where('messages.created_at', '>=', $since)
                ->count(),
            'connection_health' => $healthById,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildConnectionHealth(
        PlatformConnection $connection,
        ?string $lastInboundAt,
        ?string $lastProviderAcceptedAt,
        ?string $lastDeliveredAt,
        int $recentWebhookFailures,
        int $recentOutboundFailures,
    ): array {
        $tokenExpired = $connection->status->value === 'expired'
            || ($connection->token_expires_at !== null && $connection->token_expires_at->isPast());

        $messagingSupported = $connection->platform === PlatformIdentifier::WhatsappBusiness;
        $operationalState = $this->resolveOperationalState(
            $connection,
            $messagingSupported,
            $tokenExpired,
            $lastInboundAt,
            $lastProviderAcceptedAt,
            $recentWebhookFailures,
            $recentOutboundFailures,
        );

        $nextActions = [];
        if ($tokenExpired) {
            $nextActions[] = 'Reconnect '.$connection->platform->label().' — credentials expired.';
        } elseif ($connection->isSuccessfullyConnected() && $messagingSupported && ! $connection->webhook_subscribed) {
            $nextActions[] = 'Confirm Meta webhook subscription for '.$connection->display_name.'.';
        } elseif ($connection->isSuccessfullyConnected() && $messagingSupported && ! $connection->outbound_enabled) {
            $nextActions[] = 'Outbound is stopped for '.$connection->display_name.'. Reconnect or re-enable after fixing credentials.';
        } elseif ($connection->isSuccessfullyConnected() && $messagingSupported && $lastInboundAt === null) {
            $nextActions[] = 'Send a test WhatsApp message to verify webhook ingestion for '.$connection->display_name.'.';
        } elseif ($recentWebhookFailures > 0) {
            $nextActions[] = 'Review recent webhook processing failures for '.$connection->display_name.'.';
        } elseif ($recentOutboundFailures > 0) {
            $nextActions[] = 'Review outbound delivery failures for '.$connection->display_name.' (provider acceptance ≠ delivery).';
        }

        if (! $messagingSupported && $connection->isSuccessfullyConnected()) {
            $nextActions[] = $connection->platform->label().' messaging is not enabled — treat connection metadata as non-operational.';
        }

        return [
            'operational_state' => $operationalState,
            'operational_state_label' => $this->operationalStateLabel($operationalState),
            'messaging_supported' => $messagingSupported,
            'last_successful_inbound_at' => $lastInboundAt,
            'last_provider_accepted_at' => $lastProviderAcceptedAt,
            'last_delivered_at' => $lastDeliveredAt,
            'recent_webhook_failures' => $recentWebhookFailures,
            'recent_outbound_failures' => $recentOutboundFailures,
            'next_actions' => $nextActions,
            'notes' => [
                'provider_accepted_vs_delivered' => 'Provider accepted means Meta returned a wamid. Delivered requires a status webhook.',
                'connected_vs_operational' => 'Connected means OAuth asset binding succeeded. Operational requires verified inbound or outbound evidence.',
            ],
        ];
    }

    private function resolveOperationalState(
        PlatformConnection $connection,
        bool $messagingSupported,
        bool $tokenExpired,
        ?string $lastInboundAt,
        ?string $lastProviderAcceptedAt,
        int $recentWebhookFailures,
        int $recentOutboundFailures,
    ): string {
        if ($connection->status->value === 'disconnected' || $connection->disconnected_at !== null) {
            return 'disconnected';
        }

        if ($tokenExpired || $connection->status->value === 'error') {
            return 'action_required';
        }

        if (! $connection->isSuccessfullyConnected()) {
            return 'not_connected';
        }

        if (! $messagingSupported) {
            return 'connected_not_operational';
        }

        if (! $connection->webhook_subscribed || ! $connection->outbound_enabled) {
            return 'action_required';
        }

        if ($recentWebhookFailures > 0 || $recentOutboundFailures > 0) {
            return 'action_required';
        }

        if ($lastInboundAt !== null || $lastProviderAcceptedAt !== null) {
            return 'operational';
        }

        return 'connected_unverified';
    }

    private function operationalStateLabel(string $state): string
    {
        return match ($state) {
            'operational' => 'Operational',
            'connected_unverified' => 'Connected — awaiting activity',
            'connected_not_operational' => 'Connected — messaging not enabled',
            'action_required' => 'Action required',
            'disconnected' => 'Disconnected',
            default => 'Not connected',
        };
    }

    /**
     * @param  Collection<int, PlatformConnection>  $connections
     * @param  array<int, array<string, mixed>>  $healthById
     * @return list<array{id: string, label: string, done: bool, next_action: ?string}>
     */
    private function setupChecklist(Business $business, Collection $connections, array $healthById): array
    {
        $setting = ChatbotSetting::query()->where('business_id', $business->id)->first();
        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->first();
        $whatsappConnections = $connections->filter(
            fn (PlatformConnection $c) => $c->platform === PlatformIdentifier::WhatsappBusiness
        );
        $whatsappConnected = $whatsappConnections->contains(
            fn (PlatformConnection $c) => $c->isSuccessfullyConnected()
        );
        $whatsappVerified = $whatsappConnections->contains(function (PlatformConnection $c) use ($healthById): bool {
            $health = $healthById[(int) $c->id] ?? null;

            return is_array($health) && ($health['operational_state'] ?? null) === 'operational';
        });

        return [
            [
                'id' => 'chatbot_active',
                'label' => 'Chatbot activated',
                'done' => $setting !== null && $setting->status->value === 'active',
                'next_action' => ($setting === null || $setting->status->value !== 'active')
                    ? 'Activate the chatbot from Control Center when ready to operate.'
                    : null,
            ],
            [
                'id' => 'business_knowledge',
                'label' => 'Business knowledge saved',
                'done' => $knowledge !== null,
                'next_action' => $knowledge === null
                    ? 'Save business knowledge so the assistant has tenant-specific facts.'
                    : null,
            ],
            [
                'id' => 'meta_app',
                'label' => 'Meta app credentials configured on server',
                'done' => IntegrationRegistry::metaAppConfigured(),
                'next_action' => IntegrationRegistry::metaAppConfigured()
                    ? null
                    : 'Set META_APP_ID, META_APP_SECRET, and META_OAUTH_REDIRECT_URI on the server.',
            ],
            [
                'id' => 'whatsapp_connected',
                'label' => 'WhatsApp account connected',
                'done' => $whatsappConnected,
                'next_action' => $whatsappConnected
                    ? null
                    : 'Connect WhatsApp Business Platform via Setup and complete Meta authorization.',
            ],
            [
                'id' => 'whatsapp_verified',
                'label' => 'WhatsApp messaging verified (inbound or outbound evidence)',
                'done' => $whatsappVerified,
                'next_action' => ($whatsappConnected && ! $whatsappVerified)
                    ? 'Verify WhatsApp by receiving an inbound message or confirming an accepted outbound send.'
                    : null,
            ],
        ];
    }

    /**
     * @param  list<int>  $connectionIds
     * @return array<int, string>
     */
    private function lastInboundByConnection(Business $business, array $connectionIds): array
    {
        if ($connectionIds === []) {
            return [];
        }

        return Conversation::query()
            ->where('business_id', $business->id)
            ->whereIn('platform_connection_id', $connectionIds)
            ->whereNotNull('last_customer_inbound_at')
            ->groupBy('platform_connection_id')
            ->select([
                'platform_connection_id',
                DB::raw('MAX(last_customer_inbound_at) as last_at'),
            ])
            ->pluck('last_at', 'platform_connection_id')
            ->map(fn ($value) => CarbonImmutable::parse((string) $value)->toIso8601String())
            ->all();
    }

    /**
     * @param  list<int>  $connectionIds
     * @return array<int, string>
     */
    private function lastProviderAcceptedByConnection(Business $business, array $connectionIds): array
    {
        if ($connectionIds === []) {
            return [];
        }

        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $business->id)
            ->whereIn('conversations.platform_connection_id', $connectionIds)
            ->whereNotNull('messages.provider_accepted_at')
            ->groupBy('conversations.platform_connection_id')
            ->select([
                'conversations.platform_connection_id',
                DB::raw('MAX(messages.provider_accepted_at) as last_at'),
            ])
            ->pluck('last_at', 'platform_connection_id')
            ->map(fn ($value) => CarbonImmutable::parse((string) $value)->toIso8601String())
            ->all();
    }

    /**
     * @param  list<int>  $connectionIds
     * @return array<int, string>
     */
    private function lastDeliveredByConnection(Business $business, array $connectionIds): array
    {
        if ($connectionIds === []) {
            return [];
        }

        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $business->id)
            ->whereIn('conversations.platform_connection_id', $connectionIds)
            ->whereNotNull('messages.delivered_at')
            ->groupBy('conversations.platform_connection_id')
            ->select([
                'conversations.platform_connection_id',
                DB::raw('MAX(messages.delivered_at) as last_at'),
            ])
            ->pluck('last_at', 'platform_connection_id')
            ->map(fn ($value) => CarbonImmutable::parse((string) $value)->toIso8601String())
            ->all();
    }

    /**
     * @param  list<int>  $connectionIds
     * @return array<int, int>
     */
    private function recentWebhookFailuresByConnection(
        Business $business,
        array $connectionIds,
        CarbonImmutable $since,
    ): array {
        if ($connectionIds === []) {
            return [];
        }

        return PlatformWebhookEvent::query()
            ->where('business_id', $business->id)
            ->whereIn('platform_connection_id', $connectionIds)
            ->where('status', 'failed')
            ->where('received_at', '>=', $since)
            ->groupBy('platform_connection_id')
            ->select([
                'platform_connection_id',
                DB::raw('COUNT(*) as aggregate_count'),
            ])
            ->pluck('aggregate_count', 'platform_connection_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * @param  list<int>  $connectionIds
     * @return array<int, int>
     */
    private function recentOutboundFailuresByConnection(
        Business $business,
        array $connectionIds,
        CarbonImmutable $since,
    ): array {
        if ($connectionIds === []) {
            return [];
        }

        return Message::query()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('conversations.business_id', $business->id)
            ->whereIn('conversations.platform_connection_id', $connectionIds)
            ->whereIn('messages.delivery_status', [
                MessageDeliveryStatus::Failed->value,
                MessageDeliveryStatus::ActionRequired->value,
            ])
            ->where('messages.updated_at', '>=', $since)
            ->groupBy('conversations.platform_connection_id')
            ->select([
                'conversations.platform_connection_id',
                DB::raw('COUNT(*) as aggregate_count'),
            ])
            ->pluck('aggregate_count', 'platform_connection_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }
}
