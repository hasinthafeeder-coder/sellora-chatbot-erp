<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use App\Domain\Conversations\Services\ConversationInboxService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Aggregates tenant-scoped Chatbot Control Center data.
 *
 * Does not invent packages, credits, connected accounts, or successful connection states.
 * Billing overview is sourced from AiUsageBillingService (estimates only).
 */
class ChatbotControlCenterService
{
    public function __construct(
        private readonly PlatformConnectionService $connections,
        private readonly ConversationInboxService $inbox,
        private readonly AiUsageBillingService $aiUsageBilling,
        private readonly PlatformOperationalHealthService $operationalHealth,
    ) {}

    /**
     * @return array{
     *     chatbot_status: string,
     *     chatbot_status_label: string,
     *     setting: ?ChatbotSetting,
     *     conversation_total: int,
     *     conversations_needing_human: int,
     *     conversations_assigned: int,
     *     conversations_resolved: int,
     *     platforms: list<array<string, mixed>>,
     *     connections: Collection<int, PlatformConnection>,
     *     billing: array<string, mixed>,
     *     health: array<string, mixed>
     * }
     */
    public function overviewForBusiness(Business $business): array
    {
        $setting = ChatbotSetting::query()
            ->where('business_id', $business->id)
            ->first();

        $status = $this->resolveStatus($setting);
        $conversationCounts = $this->inbox->countsForBusiness($business);
        $connections = $this->connections->listForBusiness($business);
        $health = $this->operationalHealth->forBusiness($business, $connections);

        return [
            'chatbot_status' => $status,
            'chatbot_status_label' => $this->statusLabel($status),
            'setting' => $setting,
            'conversation_total' => $conversationCounts['total'],
            'conversations_needing_human' => $conversationCounts['needs_human'],
            'conversations_assigned' => $conversationCounts['assigned'],
            'conversations_resolved' => $conversationCounts['resolved'],
            'platforms' => $this->platformRows($connections, $health['connection_health']),
            'connections' => $connections,
            'billing' => $this->aiUsageBilling->tenantUsageOverview($business),
            'health' => $health,
        ];
    }

    public function activate(Business $business): ChatbotSetting
    {
        return $this->persistStatus($business, ChatbotStatus::Active);
    }

    public function pause(Business $business): ChatbotSetting
    {
        $setting = ChatbotSetting::query()
            ->where('business_id', $business->id)
            ->first();

        if ($setting === null) {
            throw new InvalidArgumentException('Chatbot is not configured for this business.');
        }

        return $this->persistStatus($business, ChatbotStatus::Paused);
    }

    private function persistStatus(Business $business, ChatbotStatus $status): ChatbotSetting
    {
        return DB::transaction(function () use ($business, $status): ChatbotSetting {
            $setting = ChatbotSetting::query()
                ->where('business_id', $business->id)
                ->lockForUpdate()
                ->first();

            if ($setting === null) {
                $setting = new ChatbotSetting([
                    'business_id' => $business->id,
                ]);
            }

            $setting->status = $status;
            $setting->save();

            return $setting->refresh();
        });
    }

    private function resolveStatus(?ChatbotSetting $setting): string
    {
        if ($setting === null) {
            return 'not_configured';
        }

        return $setting->status->value;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            ChatbotStatus::Active->value => ChatbotStatus::Active->label(),
            ChatbotStatus::Paused->value => ChatbotStatus::Paused->label(),
            default => 'Not Configured',
        };
    }

    /**
     * @param  Collection<int, PlatformConnection>  $connections
     * @param  array<int, array<string, mixed>>  $connectionHealth
     * @return list<array<string, mixed>>
     */
    private function platformRows(Collection $connections, array $connectionHealth = []): array
    {
        $byPlatform = $connections->groupBy(
            fn (PlatformConnection $connection) => $connection->platform->value
        );

        $rows = [];

        foreach (IntegrationRegistry::platforms() as $platform) {
            /** @var Collection<int, PlatformConnection> $platformConnections */
            $platformConnections = $byPlatform->get($platform['id']->value, collect());

            $activeConnections = $platformConnections
                ->filter(fn (PlatformConnection $connection) => $connection->isSuccessfullyConnected())
                ->values();

            $payloads = $platformConnections
                ->map(fn (PlatformConnection $connection) => $this->publicConnectionPayload(
                    $connection,
                    $connectionHealth[(int) $connection->id] ?? null,
                ))
                ->values()
                ->all();

            $rows[] = [
                'id' => $platform['id']->value,
                'label' => $platform['label'],
                'oauth_ready' => $platform['oauth_ready'],
                'setup_note' => $platform['setup_note'],
                'messaging_supported' => $platform['id'] === PlatformIdentifier::WhatsappBusiness,
                'has_successful_connection' => $activeConnections->isNotEmpty(),
                'has_operational_connection' => collect($payloads)->contains(
                    fn (array $row) => ($row['operational_state'] ?? null) === 'operational'
                ),
                'connections' => $payloads,
                'display_status' => $this->platformDisplayStatus($platformConnections, $payloads, $platform['oauth_ready']),
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, PlatformConnection>  $connections
     * @param  list<array<string, mixed>>  $payloads
     */
    private function platformDisplayStatus(Collection $connections, array $payloads, bool $oauthReady): string
    {
        if (collect($payloads)->contains(fn (array $row) => ($row['operational_state'] ?? null) === 'operational')) {
            return 'Operational';
        }

        if (collect($payloads)->contains(fn (array $row) => ($row['operational_state'] ?? null) === 'action_required')) {
            return 'Action required';
        }

        if (collect($payloads)->contains(fn (array $row) => ($row['operational_state'] ?? null) === 'connected_unverified')) {
            return 'Connected — awaiting activity';
        }

        if (collect($payloads)->contains(fn (array $row) => ($row['operational_state'] ?? null) === 'connected_not_operational')) {
            return 'Connected — messaging not enabled';
        }

        if ($connections->contains(fn (PlatformConnection $c) => $c->isSuccessfullyConnected())) {
            return PlatformConnectionStatus::Connected->label();
        }

        if ($connections->isEmpty()) {
            return $oauthReady ? 'Not connected' : 'Setup not configured';
        }

        /** @var PlatformConnection $latest */
        $latest = $connections->sortByDesc('updated_at')->first();

        return $latest->status->label();
    }

    /**
     * Safe fields only — credentials never included.
     *
     * @param  array<string, mixed>|null  $health
     * @return array<string, mixed>
     */
    private function publicConnectionPayload(PlatformConnection $connection, ?array $health = null): array
    {
        $tokenExpired = $connection->status->value === 'expired'
            || ($connection->token_expires_at !== null && $connection->token_expires_at->isPast());

        $operationalState = $health['operational_state'] ?? (
            $connection->isSuccessfullyConnected() ? 'connected_unverified' : 'not_connected'
        );

        return [
            'id' => $connection->id,
            'platform' => $connection->platform->value,
            'platform_label' => $connection->platform->label(),
            'external_account_id' => $connection->external_account_id,
            'display_name' => $connection->display_name,
            'status' => $connection->status->value,
            'status_label' => $connection->status->label(),
            'is_successfully_connected' => $connection->isSuccessfullyConnected(),
            'webhook_subscribed' => $connection->webhook_subscribed,
            'outbound_enabled' => (bool) $connection->outbound_enabled,
            'connection_ready' => $connection->isSuccessfullyConnected(),
            'webhook_ready' => $connection->isSuccessfullyConnected() && (bool) $connection->webhook_subscribed,
            'outbound_ready' => $connection->allowsOutboundDispatch(),
            'operational_state' => $operationalState,
            'operational_state_label' => $health['operational_state_label']
                ?? ($connection->isSuccessfullyConnected() ? 'Connected — awaiting activity' : 'Not connected'),
            'is_operational' => $operationalState === 'operational',
            'messaging_supported' => (bool) ($health['messaging_supported'] ?? (
                $connection->platform === PlatformIdentifier::WhatsappBusiness
            )),
            'last_successful_inbound_at' => $health['last_successful_inbound_at'] ?? null,
            'last_provider_accepted_at' => $health['last_provider_accepted_at'] ?? null,
            'last_delivered_at' => $health['last_delivered_at'] ?? null,
            'recent_webhook_failures' => (int) ($health['recent_webhook_failures'] ?? 0),
            'recent_outbound_failures' => (int) ($health['recent_outbound_failures'] ?? 0),
            'next_actions' => $health['next_actions'] ?? [],
            'action_required' => $tokenExpired
                || $operationalState === 'action_required',
            'token_expires_at' => $connection->token_expires_at?->toIso8601String(),
            'last_checked_at' => $connection->last_checked_at?->toIso8601String(),
            'disconnected_at' => $connection->disconnected_at?->toIso8601String(),
            'updated_at' => $connection->updated_at?->toIso8601String(),
        ];
    }
}
