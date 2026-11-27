<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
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
 * Billing surfaces remain unavailable until subscription/credit tables exist.
 */
class ChatbotControlCenterService
{
    public function __construct(
        private readonly PlatformConnectionService $connections,
        private readonly ConversationInboxService $inbox,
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
     *     billing: array{available: false, package: null, credit_balance: null, usage_summary: null, message: string}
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

        return [
            'chatbot_status' => $status,
            'chatbot_status_label' => $this->statusLabel($status),
            'setting' => $setting,
            'conversation_total' => $conversationCounts['total'],
            'conversations_needing_human' => $conversationCounts['needs_human'],
            'conversations_assigned' => $conversationCounts['assigned'],
            'conversations_resolved' => $conversationCounts['resolved'],
            'platforms' => $this->platformRows($connections),
            'connections' => $connections,
            'billing' => [
                'available' => false,
                'package' => null,
                'credit_balance' => null,
                'usage_summary' => null,
                'message' => 'Subscription packages and AI credit balances are not available yet.',
            ],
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
     * @return list<array<string, mixed>>
     */
    private function platformRows(Collection $connections): array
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

            $rows[] = [
                'id' => $platform['id']->value,
                'label' => $platform['label'],
                'oauth_ready' => $platform['oauth_ready'],
                'setup_note' => $platform['setup_note'],
                'has_successful_connection' => $activeConnections->isNotEmpty(),
                'connections' => $platformConnections
                    ->map(fn (PlatformConnection $connection) => $this->publicConnectionPayload($connection))
                    ->values()
                    ->all(),
                'display_status' => $this->platformDisplayStatus($platformConnections, $platform['oauth_ready']),
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, PlatformConnection>  $connections
     */
    private function platformDisplayStatus(Collection $connections, bool $oauthReady): string
    {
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
     * @return array<string, mixed>
     */
    private function publicConnectionPayload(PlatformConnection $connection): array
    {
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
            'action_required' => $connection->status->value === 'expired'
                || ($connection->token_expires_at !== null && $connection->token_expires_at->isPast()),
            'token_expires_at' => $connection->token_expires_at?->toIso8601String(),
            'last_checked_at' => $connection->last_checked_at?->toIso8601String(),
            'disconnected_at' => $connection->disconnected_at?->toIso8601String(),
            'updated_at' => $connection->updated_at?->toIso8601String(),
        ];
    }
}
