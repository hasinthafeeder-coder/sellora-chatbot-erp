<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Exceptions\MetaConversionSendException;
use App\Domain\Attribution\Jobs\DispatchMetaConversionEvent;
use App\Domain\Attribution\Models\ConversationAttribution;
use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Worker for the Meta conversion outbox.
 *
 * Claim → gates → send (outside any DB transaction) → complete.
 *
 * - Every lookup is keyed by the event row's business_id; there is no
 *   fallback to another business's connection, dataset or WABA.
 * - Gates are re-evaluated on every attempt, so disabling the module, the
 *   platform kill switch or the business opt-in takes effect for queued rows.
 * - A row lease (locked_until + claim_token) stops two workers sending the
 *   same event. A lease that expires while `processing` means a worker died
 *   mid-send: the row goes to `action_required`, never back to the queue.
 * - Payload: approved contract only — order value/currency/internal id and an
 *   observed ctwa_clid. No phone, email, name or address is sent or stored.
 */
class MetaConversionDispatcher
{
    private const BLOCKED_RECHECK_MINUTES = 10;

    public function __construct(
        private readonly MetaConversionsApiClient $client,
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    public function dispatch(int $eventId): ?MetaConversionEvent
    {
        $claim = $this->claim($eventId);
        if ($claim === null || ! isset($claim['send'])) {
            return $claim['event'] ?? null;
        }

        /** @var MetaConversionEvent $event */
        $event = $claim['event'];
        $send = $claim['send'];

        try {
            $result = $this->client->send($send['dataset_id'], $send['token'], $this->payload($event, $send));
        } catch (MetaConversionSendException $e) {
            return $this->completeFailure($event, $send['claim_token'], $e);
        }

        return $this->completeSuccess($event, $send['claim_token'], $result);
    }

    /**
     * @param  array{waba_id: string, ctwa_clid: string}  $send
     * @return array<string, mixed>
     */
    public function payload(MetaConversionEvent $event, array $send): array
    {
        return [
            'event_name' => $event->event_name,
            'event_time' => $event->event_time->getTimestamp(),
            'event_id' => $event->event_id,
            'action_source' => 'business_messaging',
            'messaging_channel' => 'whatsapp',
            'user_data' => [
                'whatsapp_business_account_id' => $send['waba_id'],
                'ctwa_clid' => $send['ctwa_clid'],
            ],
            'custom_data' => [
                'currency' => $event->currency,
                // Wire-format conversion only; the stored amount stays DECIMAL(12,2).
                'value' => (float) (string) $event->value,
                'order_id' => (string) $event->order_id,
            ],
        ];
    }

    /**
     * @return array{event: MetaConversionEvent, send?: array{token: string, dataset_id: string, waba_id: string, ctwa_clid: string, claim_token: string}}|null
     */
    private function claim(int $eventId): ?array
    {
        return DB::transaction(function () use ($eventId): ?array {
            /** @var MetaConversionEvent|null $event */
            $event = MetaConversionEvent::query()->whereKey($eventId)->lockForUpdate()->first();
            if ($event === null) {
                return null;
            }

            if ($event->status === MetaConversionEventStatus::Processing) {
                if ($event->locked_until !== null && $event->locked_until->isFuture()) {
                    return ['event' => $event];
                }

                return ['event' => $this->park($event, MetaConversionEventStatus::ActionRequired, 'lease_expired',
                    'A worker stopped mid-send; delivery to Meta is unknown. Verify in Events Manager before requeueing.')];
            }

            if (! in_array($event->status, MetaConversionEventStatus::dispatchable(), true)) {
                return ['event' => $event];
            }

            if ($event->status === MetaConversionEventStatus::RetryScheduled
                && $event->next_attempt_at !== null && $event->next_attempt_at->isFuture()) {
                return ['event' => $event];
            }

            $maxAgeHours = (int) config('meta.capi.max_event_age_hours', 168);
            if ($event->event_time->lt(now()->subHours($maxAgeHours))) {
                return ['event' => $this->park($event, MetaConversionEventStatus::Expired, 'event_too_old')];
            }

            $order = Order::query()
                ->where('business_id', $event->business_id)
                ->whereKey($event->order_id)
                ->first();
            if ($order === null || $order->status !== OrderStatus::Confirmed) {
                return ['event' => $this->park($event, MetaConversionEventStatus::Cancelled, 'order_not_eligible')];
            }

            $connection = MetaMarketingConnection::query()
                ->where('business_id', $event->business_id)
                ->first();
            if ($connection === null) {
                return ['event' => $this->block($event, 'connection_missing')];
            }

            if (! $connection->capi_enabled) {
                return ['event' => $this->park($event, MetaConversionEventStatus::Cancelled, 'opt_in_withdrawn')];
            }

            if (! (bool) config('meta.capi.enabled', false)) {
                return ['event' => $this->block($event, 'platform_disabled')];
            }

            if (! $this->entitlements->isEnabled((int) $event->business_id, BusinessModule::MetaAdsManager)) {
                return ['event' => $this->block($event, 'module_disabled')];
            }

            if (! $connection->hasUsableToken()) {
                return ['event' => $this->block($event, 'connection_missing')];
            }

            if (blank($connection->capi_dataset_id) || blank($connection->capi_waba_id)
                || $connection->capi_dataset_verified_at === null) {
                return ['event' => $this->block($event, 'dataset_unverified')];
            }

            $identity = $this->resolveIdentity($order);
            if ($identity === null) {
                return ['event' => $this->park($event, MetaConversionEventStatus::Skipped, 'no_permitted_identifier')];
            }

            if ($identity['waba_id'] !== (string) $connection->capi_waba_id) {
                return ['event' => $this->block($event, 'waba_mismatch')];
            }

            $claimToken = Str::random(40);
            $event->forceFill([
                'status' => MetaConversionEventStatus::Processing->value,
                'attempts' => $event->attempts + 1,
                'claim_token' => $claimToken,
                'locked_until' => now()->addSeconds((int) config('meta.capi.lease_seconds', 300)),
                'last_attempt_at' => now(),
                'next_attempt_at' => null,
                'status_reason' => null,
                'dataset_id' => (string) $connection->capi_dataset_id,
            ])->save();

            return [
                'event' => $event,
                'send' => [
                    'token' => (string) ($connection->credentials()['access_token'] ?? ''),
                    'dataset_id' => (string) $connection->capi_dataset_id,
                    'waba_id' => $identity['waba_id'],
                    'ctwa_clid' => $identity['ctwa_clid'],
                    'claim_token' => $claimToken,
                ],
            ];
        });
    }

    /**
     * Observed click-to-WhatsApp click id and the WABA of the order's own
     * WhatsApp conversation, both scoped to the order's business.
     *
     * @return array{waba_id: string, ctwa_clid: string}|null
     */
    private function resolveIdentity(Order $order): ?array
    {
        if ($order->conversation_id === null) {
            return null;
        }

        $conversation = Conversation::query()
            ->where('business_id', $order->business_id)
            ->whereKey($order->conversation_id)
            ->first();
        if ($conversation === null || $conversation->platform_connection_id === null) {
            return null;
        }

        $clid = ConversationAttribution::query()
            ->where('business_id', $order->business_id)
            ->where('conversation_id', $conversation->id)
            ->where('platform', 'whatsapp')
            ->where('observation_quality', 'observed')
            ->whereNotNull('ctwa_clid')
            ->orderBy('id')
            ->value('ctwa_clid');
        if (blank($clid)) {
            return null;
        }

        $platformConnection = PlatformConnection::query()
            ->where('business_id', $order->business_id)
            ->whereKey($conversation->platform_connection_id)
            ->where('platform', PlatformIdentifier::WhatsappBusiness->value)
            ->first();
        $wabaId = (string) data_get($platformConnection?->provider_metadata, 'waba_id', '');
        if ($wabaId === '' || ! ctype_digit($wabaId)) {
            return null;
        }

        return ['waba_id' => $wabaId, 'ctwa_clid' => (string) $clid];
    }

    /**
     * @param  array{events_received: int, fbtrace_id: ?string}  $result
     */
    private function completeSuccess(MetaConversionEvent $event, string $claimToken, array $result): ?MetaConversionEvent
    {
        $done = $this->withClaim($event, $claimToken, function (MetaConversionEvent $locked) use ($result): void {
            $locked->forceFill([
                'status' => MetaConversionEventStatus::Sent->value,
                'sent_at' => now(),
                'provider_response' => $result,
                'last_error_code' => null,
                'last_error' => null,
                'status_reason' => null,
            ])->save();
        });

        $this->log('meta_capi.event_sent', $done ?? $event);

        return $done;
    }

    private function completeFailure(MetaConversionEvent $event, string $claimToken, MetaConversionSendException $e): ?MetaConversionEvent
    {
        $retryAt = null;

        $done = $this->withClaim($event, $claimToken, function (MetaConversionEvent $locked) use ($e, &$retryAt): void {
            $fields = [
                'last_error_code' => $e->errorCode,
                'last_error' => mb_substr($e->getMessage(), 0, 500),
            ];

            if ($e->isAmbiguous()) {
                $fields += [
                    'status' => MetaConversionEventStatus::ActionRequired->value,
                    'status_reason' => 'ambiguous_send',
                ];
            } elseif ($e->isRetryable() && $locked->attempts < (int) config('meta.capi.max_attempts', 5)) {
                $retryAt = now()->addSeconds($this->backoffSeconds($locked->attempts));
                $fields += [
                    'status' => MetaConversionEventStatus::RetryScheduled->value,
                    'status_reason' => null,
                    'next_attempt_at' => $retryAt,
                ];
            } else {
                $fields += [
                    'status' => MetaConversionEventStatus::Failed->value,
                    'status_reason' => $e->isRetryable() ? 'retry_exhausted' : 'permanent_error',
                    'failed_at' => now(),
                ];
            }

            $locked->forceFill($fields)->save();

            if ($e->isCredentialProblem()) {
                MetaMarketingConnection::query()
                    ->where('business_id', $locked->business_id)
                    ->update(['capi_last_error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
            }
        });

        if ($done !== null && $retryAt !== null) {
            DispatchMetaConversionEvent::dispatch($done->id)->delay($retryAt);
        }

        $this->log('meta_capi.event_send_failed', $done ?? $event, ['error_code' => $e->errorCode]);

        return $done;
    }

    /**
     * Apply a completion only if this worker still holds the claim.
     *
     * @param  callable(MetaConversionEvent): void  $apply
     */
    private function withClaim(MetaConversionEvent $event, string $claimToken, callable $apply): ?MetaConversionEvent
    {
        return DB::transaction(function () use ($event, $claimToken, $apply): ?MetaConversionEvent {
            /** @var MetaConversionEvent|null $locked */
            $locked = MetaConversionEvent::query()->whereKey($event->id)->lockForUpdate()->first();
            if ($locked === null
                || $locked->status !== MetaConversionEventStatus::Processing
                || ! hash_equals((string) $locked->claim_token, $claimToken)) {
                Log::warning('meta_capi.claim_lost', ['meta_conversion_event_id' => $event->id]);

                return $locked;
            }

            $apply($locked);
            $locked->forceFill(['claim_token' => null, 'locked_until' => null])->save();

            return $locked;
        });
    }

    private function block(MetaConversionEvent $event, string $reason): MetaConversionEvent
    {
        $event->forceFill([
            'status' => MetaConversionEventStatus::Blocked->value,
            'status_reason' => $reason,
            'next_attempt_at' => now()->addMinutes(self::BLOCKED_RECHECK_MINUTES),
        ])->save();

        $this->log('meta_capi.event_blocked', $event, ['reason' => $reason]);

        return $event;
    }

    private function park(MetaConversionEvent $event, MetaConversionEventStatus $status, string $reason, ?string $error = null): MetaConversionEvent
    {
        $event->forceFill([
            'status' => $status->value,
            'status_reason' => $reason,
            'next_attempt_at' => null,
            'claim_token' => null,
            'locked_until' => null,
            'last_error' => $error ?? $event->last_error,
            'cancelled_at' => $status === MetaConversionEventStatus::Cancelled ? now() : $event->cancelled_at,
            'failed_at' => $status === MetaConversionEventStatus::Expired ? now() : $event->failed_at,
        ])->save();

        $this->log('meta_capi.event_parked', $event, ['reason' => $reason]);

        return $event;
    }

    private function backoffSeconds(int $attempts): int
    {
        $schedule = config('meta.capi.backoff_seconds', [60, 300, 900, 3600]);
        if (! is_array($schedule) || $schedule === []) {
            $schedule = [60];
        }

        $schedule = array_values(array_map('intval', $schedule));

        return max(1, $schedule[min(max(0, $attempts - 1), count($schedule) - 1)]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function log(string $message, MetaConversionEvent $event, array $extra = []): void
    {
        Log::info($message, array_merge([
            'business_id' => $event->business_id,
            'order_id' => $event->order_id,
            'meta_conversion_event_id' => $event->id,
            'status' => $event->status?->value,
            'attempts' => $event->attempts,
        ], $extra));
    }
}
