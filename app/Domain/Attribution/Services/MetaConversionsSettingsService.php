<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Exceptions\MetaConversionSendException;
use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Tenant-side Conversions API settings on the business's own Meta Marketing
 * connection. Every method acts on the server-resolved business only.
 *
 * - The dataset is verified by asking Meta which dataset belongs to one of
 *   this business's own WhatsApp Business Accounts, using this business's
 *   own token. A dataset that cannot be proven to belong here is never used.
 * - Opt-in is explicit and off by default. Opting out cancels unsent events;
 *   event history and the connection are kept.
 */
class MetaConversionsSettingsService
{
    public function __construct(
        private readonly MetaMarketingConnectionService $connections,
        private readonly MetaConversionsApiClient $client,
    ) {}

    public function saveDataset(Business $business, string $datasetId): MetaMarketingConnection
    {
        $datasetId = trim($datasetId);
        if (! preg_match('/^\d{5,30}$/', $datasetId)) {
            throw new InvalidArgumentException('Dataset ID must be the numeric ID shown in Meta Events Manager.');
        }

        $connection = $this->requireConnection($business);
        if ((string) $connection->capi_dataset_id !== $datasetId) {
            $connection->forceFill([
                'capi_dataset_id' => $datasetId,
                'capi_waba_id' => null,
                'capi_dataset_verified_at' => null,
                'capi_last_error' => null,
            ])->save();
        }

        return $connection->refresh();
    }

    public function verifyDataset(Business $business): MetaMarketingConnection
    {
        $connection = $this->requireConnection($business);

        if (blank($connection->capi_dataset_id)) {
            throw new InvalidArgumentException('Save a dataset ID before verifying.');
        }

        if (! $connection->hasUsableToken()) {
            throw new InvalidArgumentException('Connect Meta Marketing with an access token before verifying.');
        }

        $wabaIds = PlatformConnection::query()
            ->where('business_id', $business->id)
            ->where('platform', PlatformIdentifier::WhatsappBusiness->value)
            ->whereNull('disconnected_at')
            ->get()
            ->map(fn (PlatformConnection $c): string => (string) data_get($c->provider_metadata, 'waba_id', ''))
            ->filter(fn (string $id): bool => $id !== '' && ctype_digit($id))
            ->unique()
            ->values();

        if ($wabaIds->isEmpty()) {
            return $this->verificationFailed($connection, 'Connect WhatsApp for this business first; the dataset must belong to its WhatsApp Business Account.');
        }

        $token = (string) ($connection->credentials()['access_token'] ?? '');

        foreach ($wabaIds as $wabaId) {
            try {
                $datasetId = $this->client->datasetForWhatsAppBusinessAccount($wabaId, $token);
            } catch (MetaConversionSendException $e) {
                Log::info('meta_capi.dataset_verification_error', [
                    'business_id' => $business->id,
                    'error_code' => $e->errorCode,
                ]);

                return $this->verificationFailed($connection, $e->getMessage());
            }

            if ($datasetId !== null && $datasetId === (string) $connection->capi_dataset_id) {
                $connection->forceFill([
                    'capi_waba_id' => $wabaId,
                    'capi_dataset_verified_at' => now(),
                    'capi_last_error' => null,
                ])->save();

                return $connection->refresh();
            }
        }

        return $this->verificationFailed($connection, "The dataset is not linked to this business's WhatsApp Business Account.");
    }

    public function enable(Business $business, User $actor): MetaMarketingConnection
    {
        $connection = $this->requireConnection($business);

        if ($connection->capi_dataset_verified_at === null || blank($connection->capi_waba_id)) {
            throw new InvalidArgumentException('Verify the dataset before turning on conversion events.');
        }

        if (! $connection->capi_enabled) {
            $connection->forceFill([
                'capi_enabled' => true,
                'capi_enabled_at' => now(),
                'capi_enabled_by_user_id' => $actor->id,
            ])->save();

            Log::info('meta_capi.opt_in_enabled', ['business_id' => $business->id, 'user_id' => $actor->id]);
        }

        return $connection->refresh();
    }

    /**
     * @return int number of unsent events cancelled
     */
    public function disable(Business $business, User $actor): int
    {
        $connection = $this->requireConnection($business);

        return DB::transaction(function () use ($business, $actor, $connection): int {
            $connection->forceFill([
                'capi_enabled' => false,
                'capi_enabled_at' => null,
                'capi_enabled_by_user_id' => $actor->id,
            ])->save();

            $cancelled = MetaConversionEvent::query()
                ->where('business_id', $business->id)
                ->whereIn('status', array_map(fn ($s) => $s->value, MetaConversionEventStatus::dispatchable()))
                ->update([
                    'status' => MetaConversionEventStatus::Cancelled->value,
                    'status_reason' => 'opt_in_withdrawn',
                    'cancelled_at' => now(),
                    'next_attempt_at' => null,
                    'updated_at' => now(),
                ]);

            Log::info('meta_capi.opt_in_disabled', [
                'business_id' => $business->id,
                'user_id' => $actor->id,
                'cancelled_events' => $cancelled,
            ]);

            return $cancelled;
        });
    }

    /**
     * Tenant-safe diagnostics: counts and recent rows for this business only.
     * No tokens, click ids or customer data.
     *
     * @return array{counts: array<string, int>, recent: list<array<string, mixed>>, platform_enabled: bool}
     */
    public function diagnostics(Business $business): array
    {
        $counts = MetaConversionEvent::query()
            ->where('business_id', $business->id)
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($n): int => (int) $n)
            ->all();

        $recent = MetaConversionEvent::query()
            ->where('business_id', $business->id)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (MetaConversionEvent $e): array => [
                'id' => $e->id,
                'order_id' => $e->order_id,
                'status' => $e->status->value,
                'status_reason' => $e->status_reason,
                'last_error_code' => $e->last_error_code,
                'attempts' => $e->attempts,
                'value' => (string) $e->value,
                'currency' => $e->currency,
                'event_time' => $e->event_time?->toIso8601String(),
                'sent_at' => $e->sent_at?->toIso8601String(),
            ])
            ->all();

        return [
            'counts' => $counts,
            'recent' => $recent,
            'platform_enabled' => (bool) config('meta.capi.enabled', false),
        ];
    }

    private function requireConnection(Business $business): MetaMarketingConnection
    {
        $connection = $this->connections->forBusiness($business);
        if ($connection === null) {
            throw new InvalidArgumentException('Connect Meta Marketing first.');
        }

        return $connection;
    }

    private function verificationFailed(MetaMarketingConnection $connection, string $message): MetaMarketingConnection
    {
        $connection->forceFill([
            'capi_waba_id' => null,
            'capi_dataset_verified_at' => null,
            'capi_last_error' => mb_substr($message, 0, 500),
        ])->save();

        return $connection->refresh();
    }
}
