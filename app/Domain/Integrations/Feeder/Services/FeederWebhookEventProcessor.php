<?php

namespace App\Domain\Integrations\Feeder\Services;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Services\OrderDeliveryService;
use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventStatus;
use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventType;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Models\FeederWebhookEvent;
use App\Domain\Orders\Models\Order;
use App\Domain\StaffInbox\Services\StaffInboxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies one stored Feeder webhook event. Re-entrant: the event row is locked
 * and only processable statuses are handled, so concurrent or repeated jobs
 * apply an event at most once. Delivery changes go only through
 * OrderDeliveryService; a reported cancellation never cancels the order.
 */
class FeederWebhookEventProcessor
{
    public function __construct(
        private readonly OrderDeliveryService $deliveries,
        private readonly ModuleEntitlementService $entitlements,
        private readonly StaffInboxService $inbox,
    ) {}

    /**
     * @param  ?list<FeederWebhookEventStatus>  $only  statuses this caller may process (re-checked under the row lock)
     */
    public function process(int $eventId, ?array $only = null): ?FeederWebhookEventStatus
    {
        $allowed = array_values(array_filter(
            FeederWebhookEventStatus::processable(),
            fn (FeederWebhookEventStatus $status): bool => $only === null || in_array($status, $only, true),
        ));

        return DB::transaction(function () use ($eventId, $allowed): ?FeederWebhookEventStatus {
            /** @var FeederWebhookEvent|null $event */
            $event = FeederWebhookEvent::query()->whereKey($eventId)->lockForUpdate()->first();

            if ($event === null || ! in_array($event->status, $allowed, true)) {
                return $event?->status;
            }

            $event->attempts = (int) $event->attempts + 1;

            try {
                [$status, $errorCode] = DB::transaction(fn (): array => $this->apply($event));
            } catch (Throwable $e) {
                Log::error('feeder.webhook.processing_failed', [
                    'feeder_webhook_event_id' => $event->id,
                    'business_id' => $event->business_id,
                    'exception' => $e::class,
                ]);
                [$status, $errorCode] = [FeederWebhookEventStatus::Failed, 'processing_error'];
            }

            $event->status = $status;
            $event->error_code = $errorCode;
            $event->processed_at = in_array($status, [FeederWebhookEventStatus::Held, FeederWebhookEventStatus::Failed], true) ? null : now();
            $event->save();

            Log::info('feeder.webhook.processed', [
                'feeder_webhook_event_id' => $event->id,
                'business_id' => $event->business_id,
                'status' => $status->value,
                'error_code' => $errorCode,
            ]);

            return $status;
        });
    }

    /**
     * @return array{0: FeederWebhookEventStatus, 1: ?string}
     */
    private function apply(FeederWebhookEvent $event): array
    {
        /** @var FeederConnection|null $connection */
        $connection = $event->feederConnection()->first();

        if ($connection === null || ! $connection->isGrantUsable()
            || (int) $connection->business_id !== (int) $event->business_id) {
            return [FeederWebhookEventStatus::Ignored, 'connection_inactive'];
        }

        /** @var Business $business */
        $business = $event->business()->firstOrFail();

        if (! $this->entitlements->isEnabled($business, BusinessModule::FeederIntegration)) {
            return [FeederWebhookEventStatus::Held, 'module_disabled'];
        }

        $reference = (string) $event->order_reference;
        $order = ctype_digit($reference)
            ? Order::query()->where('business_id', $business->id)->whereKey((int) $reference)->lockForUpdate()->first()
            : null;

        if ($order === null) {
            $this->review($business, $event, 'order_not_found', 'Feeder reported a delivery update for an order reference that does not match any order (#'.$reference.').');

            return [FeederWebhookEventStatus::ReviewRequired, 'order_not_found'];
        }

        $event->order_id = $order->id;
        $type = FeederWebhookEventType::tryFrom((string) $event->event_type);

        if ($type === FeederWebhookEventType::OrderCancelled) {
            $this->review($business, $event, 'cancellation_reported', 'Feeder reported order #'.$order->id.' as cancelled. The order, stock and delivery records were not changed.', $order);

            return [FeederWebhookEventStatus::ReviewRequired, 'cancellation_reported'];
        }

        if ($type === null) {
            $this->review($business, $event, 'unsupported_event_type', 'Feeder sent an unsupported event type for order #'.$order->id.'.', $order);

            return [FeederWebhookEventStatus::ReviewRequired, 'unsupported_event_type'];
        }

        $payload = (array) $event->payload;
        $outcome = $type === FeederWebhookEventType::OrderDelivered ? DeliveryOutcome::Delivered : DeliveryOutcome::Failed;

        if (($payload['lines'] ?? null) === null) {
            $blocked = $this->omittedLinesBlocker($event, $order);

            if ($blocked !== null) {
                [$code, $summary] = $blocked;
                $this->review($business, $event, $code, 'Feeder delivery update for order #'.$order->id.' has no lines and was not applied: '.$summary, $order);

                return [FeederWebhookEventStatus::ReviewRequired, $code];
            }
        }

        try {
            $this->deliveries->recordOutcome($business, $order, [
                'outcome' => $outcome,
                'source' => DeliverySource::Feeder,
                'occurred_at' => CarbonImmutable::parse((string) $payload['occurred_at'])->setTimezone(config('app.timezone')),
                'lines' => $payload['lines'] ?? null,
                'feeder_connection_id' => (int) $connection->id,
                'feeder_webhook_event_id' => (int) $event->id,
                'idempotency_key' => 'feeder:'.$connection->id.':'.$event->external_event_id,
                'reason' => $payload['reason'] ?? ($outcome === DeliveryOutcome::Failed ? 'reported_by_feeder' : null),
                'notes' => $payload['note'] ?? null,
            ]);
        } catch (DeliveryOutcomeException $exception) {
            $this->review(
                $business,
                $event,
                $exception->errorCode,
                'Feeder delivery update for order #'.$order->id.' was not applied: '.$exception->getMessage(),
                $order,
            );

            return [FeederWebhookEventStatus::ReviewRequired, $exception->errorCode];
        }

        return [FeederWebhookEventStatus::Processed, null];
    }

    /**
     * An event without lines may only apply to the whole order when nothing can
     * be ambiguous: every line fully issued, no earlier outcome, and no other
     * unresolved Feeder event for the order. The order row is already locked.
     *
     * @return ?array{0: string, 1: string} [error code, summary] when blocked
     */
    private function omittedLinesBlocker(FeederWebhookEvent $event, Order $order): ?array
    {
        $items = $order->items()->get();

        if ($items->isEmpty() || $items->contains(fn ($item): bool => (int) $item->fulfilled_quantity !== (int) $item->quantity)) {
            return ['order_not_fully_issued', 'the order is not fully issued. Send explicit lines.'];
        }

        if (OrderDeliveryOutcome::query()->where('business_id', $order->business_id)->where('order_id', $order->id)->exists()) {
            return ['prior_delivery_outcome', 'a delivery outcome is already recorded. Send explicit lines.'];
        }

        $unresolved = FeederWebhookEvent::query()
            ->where('business_id', $event->business_id)
            ->whereKeyNot($event->id)
            ->where(fn ($query) => $query
                ->where('order_id', $order->id)
                ->orWhere('order_reference', (string) $event->order_reference))
            ->where(fn ($query) => $query
                ->where('status', FeederWebhookEventStatus::ReviewRequired->value)
                ->orWhere(fn ($earlier) => $earlier
                    ->whereIn('status', [
                        FeederWebhookEventStatus::Accepted->value,
                        FeederWebhookEventStatus::Held->value,
                        FeederWebhookEventStatus::Failed->value,
                    ])
                    ->where('id', '<', $event->id)))
            ->exists();

        if ($unresolved) {
            return ['unresolved_delivery_event', 'another delivery update for this order is unresolved. Send explicit lines.'];
        }

        return null;
    }

    private function review(Business $business, FeederWebhookEvent $event, string $reason, string $summary, ?Order $order = null): void
    {
        $this->inbox->recordFeederDeliveryReview(
            $business,
            (int) $event->id,
            $reason,
            $summary,
            [
                'event_type' => (string) $event->event_type,
                'external_event_id' => (string) $event->external_event_id,
                'order_reference' => (string) $event->order_reference,
            ],
            $order,
        );
    }
}
