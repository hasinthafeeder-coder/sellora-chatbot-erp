<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Enums\MetaConversionEventStatus;
use App\Domain\Attribution\Jobs\DispatchMetaConversionEvent;
use App\Domain\Attribution\Models\MetaConversionEvent;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Domain hook for a delivered order → one durable conversion event.
 *
 * Called by OrderDeliveryService inside its transaction once every order line
 * has an explicit terminal delivery outcome. Nothing here marks an order delivered.
 *
 * - Business, value and currency come from the server-side order snapshot only.
 * - Recorded only when the order is delivery-complete (every line delivered or
 *   failed, at least one unit delivered); re-checked here, never inferred.
 * - Value = Σ frozen unit price × delivered quantity; failed quantities and the
 *   delivery fee are excluded until LD-11 allocation is approved.
 * - Recorded only for confirmed orders of businesses that opted in and have the
 *   Meta Ads Manager module enabled; nothing is recorded otherwise (no backfill).
 * - Idempotent: (business, order, kind) and event_id are unique in the database.
 * - Recording runs in a savepoint, so the event commits or rolls back with the
 *   caller's delivery transaction; the send job is queued only after commit.
 * - Never throws into the delivery workflow: failures are logged without PII.
 */
class DeliveredOrderConversionRecorder
{
    public const RECONCILE_NONE = 'none';

    public const RECONCILE_RECORDED = 'recorded';

    public const RECONCILE_UNCHANGED = 'unchanged';

    public const RECONCILE_CANCELLED = 'cancelled';

    public const RECONCILE_REVIEW = 'review_required';

    public const RECONCILE_ERROR = 'error';

    private const FUTURE_TOLERANCE_SECONDS = 300;

    public function __construct(
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    public function recordDeliveredOrder(Business $business, Order $order, CarbonInterface $deliveredAt): ?MetaConversionEvent
    {
        try {
            // Own savepoint: on PostgreSQL any failed statement aborts the enclosing
            // delivery transaction unless it is rolled back to a savepoint.
            return DB::transaction(fn (): ?MetaConversionEvent => $this->record($business, $order, $deliveredAt));
        } catch (Throwable $e) {
            Log::warning('meta_capi.event_record_failed', [
                'business_id' => $business->id,
                'order_id' => $order->id,
                'exception' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * Called after a delivery correction (void / re-delivery) inside the delivery
     * transaction. The outbox row is locked so a concurrent dispatcher claim is
     * either seen (processing → review) or sees the cancellation.
     *
     * - No event yet: records one if the order is now delivery-complete.
     * - Basis unchanged (still complete, same value): nothing.
     * - Unsent (pending / retry_scheduled / blocked / failed): cancelled; the
     *   one-event-per-order guard means no replacement is recorded.
     * - Sent, processing or action_required: never changed or resent; returns
     *   RECONCILE_REVIEW so the caller opens a staff review item.
     *
     * Never throws into the delivery workflow.
     */
    public function reconcileAfterCorrection(Business $business, Order $order, ?CarbonInterface $deliveredAt): string
    {
        try {
            return DB::transaction(fn (): string => $this->reconcile($business, $order, $deliveredAt));
        } catch (Throwable $e) {
            Log::warning('meta_capi.correction_reconcile_failed', [
                'business_id' => $business->id,
                'order_id' => $order->id,
                'exception' => $e::class,
            ]);

            return self::RECONCILE_ERROR;
        }
    }

    private function reconcile(Business $business, Order $order, ?CarbonInterface $deliveredAt): string
    {
        if ((int) $order->business_id !== (int) $business->id) {
            return self::RECONCILE_NONE;
        }

        /** @var MetaConversionEvent|null $event */
        $event = MetaConversionEvent::query()
            ->where('business_id', $business->id)
            ->where('order_id', $order->id)
            ->where('event_kind', MetaConversionEvent::KIND_ORDER_DELIVERED)
            ->lockForUpdate()
            ->first();

        $items = $order->items()->get();
        $order->setRelation('items', $items);
        $complete = $order->isDeliveryComplete();

        if ($event === null) {
            if ($complete && $deliveredAt !== null) {
                return $this->record($business, $order, $deliveredAt) !== null ? self::RECONCILE_RECORDED : self::RECONCILE_NONE;
            }

            return self::RECONCILE_NONE;
        }

        if ($complete && Money::compare($this->deliveredValue($items), Money::of($event->value)) === 0) {
            return self::RECONCILE_UNCHANGED;
        }

        $unsent = array_merge(MetaConversionEventStatus::dispatchable(), [MetaConversionEventStatus::Failed]);
        if (in_array($event->status, $unsent, true)) {
            $event->forceFill([
                'status' => MetaConversionEventStatus::Cancelled->value,
                'status_reason' => 'delivery_corrected',
                'cancelled_at' => now(),
                'next_attempt_at' => null,
            ])->save();

            Log::info('meta_capi.event_cancelled_after_correction', [
                'business_id' => $business->id,
                'order_id' => $order->id,
                'meta_conversion_event_id' => $event->id,
            ]);

            return self::RECONCILE_CANCELLED;
        }

        if (in_array($event->status, [MetaConversionEventStatus::Sent, MetaConversionEventStatus::Processing, MetaConversionEventStatus::ActionRequired], true)) {
            return self::RECONCILE_REVIEW;
        }

        return self::RECONCILE_UNCHANGED;
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function deliveredValue(Collection $items): string
    {
        return $items->reduce(
            fn (string $sum, OrderItem $item): string => (int) $item->delivered_quantity > 0
                ? Money::add($sum, Money::multiply(Money::of($item->unit_price, 'Unit price'), (int) $item->delivered_quantity))
                : $sum,
            Money::zero(),
        );
    }

    /**
     * Withdraw unsent events for an order (future cancellation / refund workflows).
     * Sent events cannot be retracted from Meta and are left as history.
     */
    public function cancelUnsentForOrder(Business $business, Order $order, string $reason): int
    {
        if ((int) $order->business_id !== (int) $business->id) {
            return 0;
        }

        return MetaConversionEvent::query()
            ->where('business_id', $business->id)
            ->where('order_id', $order->id)
            ->whereIn('status', array_map(fn ($s) => $s->value, MetaConversionEventStatus::dispatchable()))
            ->update([
                'status' => MetaConversionEventStatus::Cancelled->value,
                'status_reason' => mb_substr($reason, 0, 64),
                'cancelled_at' => now(),
                'next_attempt_at' => null,
                'updated_at' => now(),
            ]);
    }

    private function record(Business $business, Order $order, CarbonInterface $deliveredAt): ?MetaConversionEvent
    {
        if ((int) $order->business_id !== (int) $business->id) {
            $this->skip($business, $order, 'cross_business_order');

            return null;
        }

        if ($deliveredAt->greaterThan(now()->addSeconds(self::FUTURE_TOLERANCE_SECONDS))) {
            $this->skip($business, $order, 'event_time_in_future');

            return null;
        }

        $order = Order::query()
            ->where('business_id', $business->id)
            ->whereKey($order->id)
            ->first();

        if ($order === null || $order->status !== OrderStatus::Confirmed) {
            $this->skip($business, $order, 'order_not_confirmed');

            return null;
        }

        if (! $this->entitlements->isEnabled($business, BusinessModule::MetaAdsManager)) {
            $this->skip($business, $order, 'module_disabled');

            return null;
        }

        $optedIn = MetaMarketingConnection::query()
            ->where('business_id', $business->id)
            ->where('capi_enabled', true)
            ->exists();

        if (! $optedIn) {
            $this->skip($business, $order, 'not_opted_in');

            return null;
        }

        $kind = MetaConversionEvent::KIND_ORDER_DELIVERED;
        $existing = $this->find($business, $order, $kind);
        if ($existing !== null) {
            return $existing;
        }

        $items = $order->items()->get();
        $order->setRelation('items', $items);

        if (! $order->isDeliveryComplete()) {
            $this->skip($business, $order, $order->totalDeliveredQuantity() > 0 ? 'delivery_incomplete' : 'nothing_delivered');

            return null;
        }

        $value = $this->deliveredValue($items);

        try {
            $event = DB::transaction(fn (): MetaConversionEvent => MetaConversionEvent::query()->create([
                'business_id' => $business->id,
                'order_id' => $order->id,
                'event_kind' => $kind,
                'event_name' => MetaConversionEvent::EVENT_PURCHASE,
                'event_id' => MetaConversionEvent::eventIdFor((int) $business->id, (int) $order->id, $kind),
                'status' => MetaConversionEventStatus::Pending->value,
                'value' => $value,
                'currency' => strtoupper((string) ($order->currency ?: $business->currency ?: 'LKR')),
                'event_time' => $deliveredAt,
            ]));
        } catch (UniqueConstraintViolationException) {
            return $this->find($business, $order, $kind);
        }

        $eventId = $event->id;
        DB::afterCommit(static fn () => DispatchMetaConversionEvent::dispatch($eventId));

        Log::info('meta_capi.event_recorded', [
            'business_id' => $business->id,
            'order_id' => $order->id,
            'meta_conversion_event_id' => $eventId,
        ]);

        return $event;
    }

    private function find(Business $business, Order $order, string $kind): ?MetaConversionEvent
    {
        return MetaConversionEvent::query()
            ->where('business_id', $business->id)
            ->where('order_id', $order->id)
            ->where('event_kind', $kind)
            ->first();
    }

    private function skip(Business $business, ?Order $order, string $reason): void
    {
        Log::info('meta_capi.event_not_recorded', [
            'business_id' => $business->id,
            'order_id' => $order?->id,
            'reason' => $reason,
        ]);
    }
}
