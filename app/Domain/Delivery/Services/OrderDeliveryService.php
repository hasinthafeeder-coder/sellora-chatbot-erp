<?php

namespace App\Domain\Delivery\Services;

use App\Domain\Attribution\Services\DeliveredOrderConversionRecorder;
use App\Domain\Businesses\Models\Business;
use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Models\OrderDeliveryOutcomeLine;
use App\Domain\Delivery\Models\OrderReturnReceipt;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderLifecycleEventService;
use App\Domain\StaffInbox\Services\StaffInboxService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The single authoritative path for delivery outcomes (staff and Feeder).
 *
 * - Only issued (fulfilled) quantity can be delivered or failed; delivery never
 *   moves stock and a failed delivery never restocks (LD-6, LD-13).
 * - `orders.status` stays `confirmed` (LD-3). Outcomes are append-only.
 * - Idempotent per `(business_id, idempotency_key)`; concurrent submissions are
 *   serialised by the order row lock.
 * - When every line has a terminal outcome and at least one unit was delivered,
 *   the Stage 3 conversion recorder is invoked inside this transaction; its send
 *   job is queued only after commit, so Meta never affects this workflow.
 * - Corrections (void / re-delivery) are new rows that refer to the outcome they
 *   correct; they require the ledger to reconcile and never move stock.
 */
class OrderDeliveryService
{
    public const MAX_BACKDATE_DAYS = 7;

    public const FUTURE_TOLERANCE_SECONDS = 300;

    public function __construct(
        private readonly DeliveredOrderConversionRecorder $conversions,
        private readonly OrderLifecycleEventService $events,
        private readonly DeliveryLedger $ledger,
        private readonly StaffInboxService $inbox,
    ) {}

    /**
     * @param  array{
     *     outcome: DeliveryOutcome|string,
     *     source: DeliverySource,
     *     occurred_at: CarbonInterface,
     *     lines?: ?list<array{order_item_id: int|string, quantity: int|string}>,
     *     actor?: ?User,
     *     feeder_connection_id?: ?int,
     *     feeder_webhook_event_id?: ?int,
     *     idempotency_key?: ?string,
     *     reason?: ?string,
     *     notes?: ?string,
     * }  $input  `lines` may be null only for Feeder: all issued quantity awaiting an outcome.
     *
     * @throws DeliveryOutcomeException
     */
    public function recordOutcome(Business $business, Order $order, array $input): OrderDeliveryOutcome
    {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new DeliveryOutcomeException('order_not_in_business', 'Order does not belong to this business.');
        }

        $outcome = $input['outcome'] instanceof DeliveryOutcome
            ? $input['outcome']
            : DeliveryOutcome::tryFrom((string) $input['outcome']);

        if ($outcome !== DeliveryOutcome::Delivered && $outcome !== DeliveryOutcome::Failed) {
            throw new DeliveryOutcomeException('invalid_outcome', 'Choose delivered or failed.');
        }

        $source = $input['source'];
        $actor = $input['actor'] ?? null;
        $feederConnectionId = $input['feeder_connection_id'] ?? null;

        if ($source === DeliverySource::Staff && $actor === null) {
            throw new DeliveryOutcomeException('actor_required', 'A staff member must record this outcome.');
        }

        if ($source === DeliverySource::Feeder && $feederConnectionId === null) {
            throw new DeliveryOutcomeException('connection_required', 'A Feeder connection is required.');
        }

        $occurredAt = CarbonImmutable::instance($input['occurred_at']);
        $this->assertOccurredAtAllowed($occurredAt);

        $reason = $this->nullableString($input['reason'] ?? null, 120);
        $notes = $this->nullableString($input['notes'] ?? null, 500);

        if ($outcome === DeliveryOutcome::Failed && $reason === null) {
            throw new DeliveryOutcomeException('reason_required', 'Enter a reason for the failed delivery.');
        }

        $requested = array_key_exists('lines', $input) && $input['lines'] !== null
            ? $this->normalizeLines($input['lines'])
            : null;

        if ($requested === null && $source === DeliverySource::Staff) {
            throw new DeliveryOutcomeException('lines_required', 'Enter a quantity for at least one line.');
        }

        $key = $this->nullableString($input['idempotency_key'] ?? null, 255) ?? 'delivery:'.Str::uuid()->toString();

        $existing = $this->findByKey($business, $key);
        if ($existing !== null) {
            return $this->replay($existing, $order, $outcome, $requested);
        }

        $created = false;

        try {
            $result = DB::transaction(function () use (
                $business, $order, $outcome, $source, $actor, $feederConnectionId, $input,
                $occurredAt, $reason, $notes, $requested, $key, &$created,
            ): OrderDeliveryOutcome {
                /** @var Order $locked */
                $locked = Order::query()
                    ->where('business_id', $business->id)
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = $this->findByKey($business, $key);
                if ($existing !== null) {
                    return $this->replay($existing, $locked, $outcome, $requested);
                }

                if ($locked->status !== OrderStatus::Confirmed) {
                    throw new DeliveryOutcomeException('order_not_confirmed', 'Only confirmed orders can record delivery outcomes.');
                }

                /** @var Collection<int, OrderItem> $items */
                $items = OrderItem::query()
                    ->where('order_id', $locked->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $quantities = $requested ?? $this->allAwaiting($items);

                if ($quantities === []) {
                    throw new DeliveryOutcomeException('nothing_eligible', 'No issued quantity is awaiting a delivery outcome.');
                }

                foreach ($quantities as $itemId => $quantity) {
                    /** @var OrderItem|null $item */
                    $item = $items->get($itemId);

                    if ($item === null) {
                        throw new DeliveryOutcomeException('line_not_in_order', "Order line #{$itemId} does not belong to this order.");
                    }

                    $awaiting = $item->awaitingDeliveryOutcomeQuantity();

                    if ($quantity > $awaiting) {
                        throw new DeliveryOutcomeException('quantity_exceeds_eligible', sprintf(
                            'Cannot record %d for line #%d: only %d issued unit(s) are awaiting a delivery outcome.',
                            $quantity,
                            $itemId,
                            $awaiting,
                        ));
                    }
                }

                $record = OrderDeliveryOutcome::query()->create([
                    'business_id' => $business->id,
                    'order_id' => $locked->id,
                    'outcome' => $outcome->value,
                    'source' => $source->value,
                    'recorded_by_user_id' => $actor?->id,
                    'feeder_connection_id' => $feederConnectionId,
                    'feeder_webhook_event_id' => $input['feeder_webhook_event_id'] ?? null,
                    'idempotency_key' => $key,
                    'occurred_at' => $occurredAt,
                    'reason' => $reason,
                    'notes' => $notes,
                ]);

                $column = $outcome === DeliveryOutcome::Delivered ? 'delivered_quantity' : 'failed_delivery_quantity';

                foreach ($quantities as $itemId => $quantity) {
                    OrderDeliveryOutcomeLine::query()->create([
                        'order_delivery_outcome_id' => $record->id,
                        'order_item_id' => $itemId,
                        'quantity' => $quantity,
                    ]);

                    /** @var OrderItem $item */
                    $item = $items->get($itemId);
                    $item->{$column} = (int) $item->{$column} + $quantity;
                    $item->save();
                }

                $locked->setRelation('items', $items->values());

                $deliveredAt = $locked->isDeliveryComplete() ? $this->latestDeliveredAt($locked) : null;
                if ($deliveredAt !== null) {
                    $this->conversions->recordDeliveredOrder($business, $locked, $deliveredAt);
                }

                $created = true;

                return $record->load('lines');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findByKey($business, $key);

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $order, $outcome, $requested);
        }

        if ($created) {
            $this->events->record(
                $business,
                OrderLifecycleEventType::DeliveryRecorded,
                $order,
                [
                    'order_delivery_outcome_id' => (int) $result->id,
                    'outcome' => $outcome->value,
                    'source' => $source->value,
                    'quantity' => (int) $result->lines->sum('quantity'),
                ],
                $actor,
            );
        }

        return $result;
    }

    private function assertOccurredAtAllowed(CarbonImmutable $occurredAt): void
    {
        $now = CarbonImmutable::now();

        if ($occurredAt->greaterThan($now->addSeconds(self::FUTURE_TOLERANCE_SECONDS))) {
            throw new DeliveryOutcomeException('occurred_at_in_future', 'Delivery time cannot be in the future.');
        }

        if ($occurredAt->lessThan($now->subDays(self::MAX_BACKDATE_DAYS))) {
            throw new DeliveryOutcomeException('occurred_at_too_old', 'Delivery time cannot be more than '.self::MAX_BACKDATE_DAYS.' days ago.');
        }
    }

    /**
     * Latest time of a delivered or re-delivered outcome that has not been voided.
     */
    public function latestDeliveredAt(Order $order): ?CarbonInterface
    {
        $voided = OrderDeliveryOutcome::query()
            ->select('corrects_outcome_id')
            ->where('business_id', $order->business_id)
            ->where('order_id', $order->id)
            ->where('outcome', DeliveryOutcome::Voided->value);

        $latest = OrderDeliveryOutcome::query()
            ->where('business_id', $order->business_id)
            ->where('order_id', $order->id)
            ->whereIn('outcome', [DeliveryOutcome::Delivered->value, DeliveryOutcome::Redelivered->value])
            ->whereNotIn('id', $voided)
            ->max('occurred_at');

        return $latest === null ? null : CarbonImmutable::parse((string) $latest);
    }

    /**
     * Void one earlier outcome (append-only). Counters are reversed by exactly
     * that outcome's lines; the original row is kept. Staff only.
     *
     * @param  array{reason?: ?string, notes?: ?string, idempotency_key?: ?string}  $input
     *
     * @throws DeliveryOutcomeException
     */
    public function voidOutcome(Business $business, Order $order, User $actor, int $targetOutcomeId, array $input): DeliveryCorrectionResult
    {
        $reason = $this->nullableString($input['reason'] ?? null, 120);
        if ($reason === null) {
            throw new DeliveryOutcomeException('reason_required', 'Enter a reason for the correction.');
        }

        return $this->correct($business, $order, $actor, DeliveryOutcome::Voided, $targetOutcomeId, null, CarbonImmutable::now(), $reason, $input);
    }

    /**
     * Record a later successful delivery of units from one failed outcome
     * (failed → delivered). No stock movement and no return receipt. Staff only.
     *
     * @param  array{
     *     lines: list<array{order_item_id: int|string, quantity: int|string}>,
     *     occurred_at: CarbonInterface,
     *     reason?: ?string,
     *     notes?: ?string,
     *     idempotency_key?: ?string,
     * }  $input
     *
     * @throws DeliveryOutcomeException
     */
    public function recordRedelivery(Business $business, Order $order, User $actor, int $failedOutcomeId, array $input): DeliveryCorrectionResult
    {
        $reason = $this->nullableString($input['reason'] ?? null, 120);
        if ($reason === null) {
            throw new DeliveryOutcomeException('reason_required', 'Enter a reason for the re-delivery.');
        }

        $occurredAt = CarbonImmutable::instance($input['occurred_at']);
        $this->assertOccurredAtAllowed($occurredAt);
        $requested = $this->normalizeLines($input['lines'] ?? null);

        return $this->correct($business, $order, $actor, DeliveryOutcome::Redelivered, $failedOutcomeId, $requested, $occurredAt, $reason, $input);
    }

    /**
     * @param  ?array<int, int>  $requested
     * @param  array<string, mixed>  $input
     */
    private function correct(
        Business $business,
        Order $order,
        User $actor,
        DeliveryOutcome $kind,
        int $targetId,
        ?array $requested,
        CarbonImmutable $occurredAt,
        string $reason,
        array $input,
    ): DeliveryCorrectionResult {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new DeliveryOutcomeException('order_not_in_business', 'Order does not belong to this business.');
        }

        $notes = $this->nullableString($input['notes'] ?? null, 500);
        $key = $this->nullableString($input['idempotency_key'] ?? null, 255) ?? 'delivery-correction:'.Str::uuid()->toString();

        $existing = $this->findByKey($business, $key);
        if ($existing !== null) {
            return new DeliveryCorrectionResult($this->replay($existing, $order, $kind, $requested, $targetId), null, true);
        }

        $conversion = null;
        $created = false;

        try {
            $record = DB::transaction(function () use (
                $business, $order, $actor, $kind, $targetId, $requested, $occurredAt, $reason, $notes, $key, &$conversion, &$created,
            ): OrderDeliveryOutcome {
                /** @var Order $locked */
                $locked = Order::query()
                    ->where('business_id', $business->id)
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = $this->findByKey($business, $key);
                if ($existing !== null) {
                    return $this->replay($existing, $locked, $kind, $requested, $targetId);
                }

                if ($locked->status !== OrderStatus::Confirmed) {
                    throw new DeliveryOutcomeException('order_not_confirmed', 'Only confirmed orders can record delivery corrections.');
                }

                /** @var Collection<int, OrderItem> $items */
                $items = OrderItem::query()
                    ->where('order_id', $locked->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $this->ledger->assertReconciled($locked, $items);

                /** @var OrderDeliveryOutcome|null $target */
                $target = OrderDeliveryOutcome::query()
                    ->where('business_id', $business->id)
                    ->where('order_id', $locked->id)
                    ->whereKey($targetId)
                    ->with('lines')
                    ->first();

                if ($target === null) {
                    throw new DeliveryOutcomeException('outcome_not_found', 'The delivery outcome to correct was not found on this order.');
                }

                $deltas = $kind === DeliveryOutcome::Voided
                    ? $this->voidDeltas($target)
                    : $this->redeliveryDeltas($target, $requested ?? [], $items, $occurredAt);

                foreach ($deltas as $itemId => [$deliveredDelta, $failedDelta]) {
                    /** @var OrderItem|null $item */
                    $item = $items->get($itemId);
                    $delivered = $item === null ? -1 : (int) $item->delivered_quantity + $deliveredDelta;
                    $failed = $item === null ? -1 : (int) $item->failed_delivery_quantity + $failedDelta;

                    if ($item === null || $delivered < 0 || $failed < 0 || $delivered + $failed > (int) $item->fulfilled_quantity) {
                        throw new DeliveryOutcomeException('ledger_mismatch', 'This correction would leave line #'.$itemId.' inconsistent with issued quantity.');
                    }
                }

                $record = OrderDeliveryOutcome::query()->create([
                    'business_id' => $business->id,
                    'order_id' => $locked->id,
                    'outcome' => $kind->value,
                    'source' => DeliverySource::Staff->value,
                    'recorded_by_user_id' => $actor->id,
                    'corrects_outcome_id' => $target->id,
                    'idempotency_key' => $key,
                    'occurred_at' => $occurredAt,
                    'reason' => $reason,
                    'notes' => $notes,
                ]);

                $lineQuantities = $kind === DeliveryOutcome::Voided
                    ? $target->lines->mapWithKeys(fn (OrderDeliveryOutcomeLine $line): array => [(int) $line->order_item_id => (int) $line->quantity])->all()
                    : ($requested ?? []);

                foreach ($lineQuantities as $itemId => $quantity) {
                    OrderDeliveryOutcomeLine::query()->create([
                        'order_delivery_outcome_id' => $record->id,
                        'order_item_id' => $itemId,
                        'quantity' => $quantity,
                    ]);
                }

                foreach ($deltas as $itemId => [$deliveredDelta, $failedDelta]) {
                    /** @var OrderItem $item */
                    $item = $items->get($itemId);
                    $item->delivered_quantity = (int) $item->delivered_quantity + $deliveredDelta;
                    $item->failed_delivery_quantity = (int) $item->failed_delivery_quantity + $failedDelta;
                    $item->save();
                }

                $locked->setRelation('items', $items->values());

                $conversion = $this->conversions->reconcileAfterCorrection(
                    $business,
                    $locked,
                    $locked->isDeliveryComplete() ? $this->latestDeliveredAt($locked) : null,
                );

                if ($conversion === DeliveredOrderConversionRecorder::RECONCILE_REVIEW
                    || $conversion === DeliveredOrderConversionRecorder::RECONCILE_ERROR) {
                    $this->inbox->recordDeliveryCorrectionReview(
                        $business,
                        $locked,
                        (int) $record->id,
                        $conversion === DeliveredOrderConversionRecorder::RECONCILE_REVIEW ? 'conversion_already_sent' : 'conversion_reconcile_failed',
                        $conversion === DeliveredOrderConversionRecorder::RECONCILE_REVIEW
                            ? 'Order #'.$locked->id.' delivery was corrected after its Meta Purchase was sent or attempted. The sent event was not changed; review it manually.'
                            : 'Order #'.$locked->id.' delivery was corrected but its Meta conversion could not be checked. Review the conversion manually.',
                        ['correction' => $kind->value],
                        $actor,
                    );
                }

                $created = true;

                return $record->load('lines');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findByKey($business, $key);

            if ($existing === null) {
                throw new DeliveryOutcomeException('already_corrected', 'This outcome was corrected by another submission. Reload the order.');
            }

            return new DeliveryCorrectionResult($this->replay($existing, $order, $kind, $requested, $targetId), null, true);
        } catch (DeliveryOutcomeException $exception) {
            if ($exception->errorCode === 'ledger_mismatch') {
                $this->inbox->recordDeliveryCorrectionReview(
                    $business,
                    $order,
                    $targetId,
                    'ledger_mismatch',
                    'Order #'.$order->id.' delivery records do not reconcile with issued stock; the correction was rejected.',
                    ['correction' => $kind->value],
                    $actor,
                );
            }

            throw $exception;
        }

        if ($created) {
            $this->events->record(
                $business,
                OrderLifecycleEventType::DeliveryCorrected,
                $order,
                [
                    'order_delivery_outcome_id' => (int) $record->id,
                    'corrects_outcome_id' => $targetId,
                    'correction' => $kind->value,
                    'quantity' => (int) $record->lines->sum('quantity'),
                    'conversion' => $conversion,
                ],
                $actor,
            );
        }

        return new DeliveryCorrectionResult($record, $conversion, ! $created);
    }

    /**
     * @return array<int, array{0: int, 1: int}> order_item_id => [delivered delta, failed delta]
     */
    private function voidDeltas(OrderDeliveryOutcome $target): array
    {
        if ($target->outcome === DeliveryOutcome::Voided) {
            throw new DeliveryOutcomeException('cannot_void_void', 'A void cannot be voided. Record the correct outcome instead.');
        }

        if ($this->isVoided($target)) {
            throw new DeliveryOutcomeException('already_voided', 'This outcome has already been voided.');
        }

        if ($target->outcome === DeliveryOutcome::Failed && $this->activeRedeliveries($target)->isNotEmpty()) {
            throw new DeliveryOutcomeException('void_redeliveries_first', 'Units of this failed outcome were re-delivered. Void the re-delivery first.');
        }

        if ($target->outcome === DeliveryOutcome::Failed && $this->hasReturnReceipts($target)) {
            throw new DeliveryOutcomeException('void_returns_first', 'Units of this failed delivery were received back. This failed outcome cannot be voided.');
        }

        [$deliveredEffect, $failedEffect] = $target->outcome->counterEffect();
        $deltas = [];
        foreach ($target->lines as $line) {
            $deltas[(int) $line->order_item_id] = [-$deliveredEffect * (int) $line->quantity, -$failedEffect * (int) $line->quantity];
        }

        return $deltas;
    }

    /**
     * @param  array<int, int>  $requested
     * @param  Collection<int, OrderItem>  $items
     * @return array<int, array{0: int, 1: int}>
     */
    private function redeliveryDeltas(OrderDeliveryOutcome $target, array $requested, Collection $items, CarbonImmutable $occurredAt): array
    {
        if ($target->outcome !== DeliveryOutcome::Failed) {
            throw new DeliveryOutcomeException('not_a_failed_outcome', 'Only a failed delivery can be re-delivered.');
        }

        if ($this->isVoided($target)) {
            throw new DeliveryOutcomeException('already_voided', 'This failed outcome was voided and cannot be re-delivered.');
        }

        // Staff forms submit minute precision; the failed attempt may carry seconds.
        if ($occurredAt->lessThan(CarbonImmutable::instance($target->occurred_at)->startOfMinute())) {
            throw new DeliveryOutcomeException('occurred_before_failure', 'A re-delivery cannot be earlier than the failed attempt.');
        }

        $failedPerItem = $target->lines->mapWithKeys(fn (OrderDeliveryOutcomeLine $line): array => [(int) $line->order_item_id => (int) $line->quantity])->all();
        $alreadyRedelivered = $this->activeRedeliveredQuantities($target);
        $alreadyReturned = $this->returnedQuantitiesForFailedOutcome($target);

        $deltas = [];
        foreach ($requested as $itemId => $quantity) {
            $remaining = ($failedPerItem[$itemId] ?? 0) - ($alreadyRedelivered[$itemId] ?? 0) - ($alreadyReturned[$itemId] ?? 0);
            $item = $items->get($itemId);

            if ($item === null || ! isset($failedPerItem[$itemId])) {
                throw new DeliveryOutcomeException('line_not_in_outcome', "Order line #{$itemId} was not part of this failed delivery.");
            }

            $stillFailed = $item === null ? 0 : $item->returnableFailedQuantity();

            if ($quantity > $remaining || $quantity > $stillFailed) {
                throw new DeliveryOutcomeException('quantity_exceeds_failed', sprintf(
                    'Cannot re-deliver %d for line #%d: only %d unit(s) of this failed delivery remain.',
                    $quantity,
                    $itemId,
                    max(0, min($remaining, $stillFailed)),
                ));
            }

            $deltas[$itemId] = [$quantity, -$quantity];
        }

        return $deltas;
    }

    public function isFailedOutcomeVoided(OrderDeliveryOutcome $outcome): bool
    {
        return $this->isVoided($outcome);
    }

    /**
     * @return array<int, int> order_item_id => re-delivered quantity
     */
    public function activeRedeliveredQuantities(OrderDeliveryOutcome $failed): array
    {
        $quantities = [];
        foreach ($this->activeRedeliveries($failed) as $redelivery) {
            foreach ($redelivery->lines as $line) {
                $itemId = (int) $line->order_item_id;
                $quantities[$itemId] = ($quantities[$itemId] ?? 0) + (int) $line->quantity;
            }
        }

        return $quantities;
    }

    private function isVoided(OrderDeliveryOutcome $outcome): bool
    {
        return OrderDeliveryOutcome::query()
            ->where('business_id', $outcome->business_id)
            ->where('order_id', $outcome->order_id)
            ->where('outcome', DeliveryOutcome::Voided->value)
            ->where('corrects_outcome_id', $outcome->id)
            ->exists();
    }

    private function hasReturnReceipts(OrderDeliveryOutcome $failed): bool
    {
        return OrderReturnReceipt::query()
            ->where('business_id', $failed->business_id)
            ->where('order_id', $failed->order_id)
            ->where('order_delivery_outcome_id', $failed->id)
            ->exists();
    }

    /**
     * @return array<int, int>
     */
    private function returnedQuantitiesForFailedOutcome(OrderDeliveryOutcome $failed): array
    {
        $rows = DB::table('order_return_receipt_lines')
            ->join('order_return_receipts', 'order_return_receipts.id', '=', 'order_return_receipt_lines.order_return_receipt_id')
            ->where('order_return_receipts.business_id', $failed->business_id)
            ->where('order_return_receipts.order_id', $failed->order_id)
            ->where('order_return_receipts.order_delivery_outcome_id', $failed->id)
            ->groupBy('order_return_receipt_lines.order_item_id')
            ->selectRaw('order_return_receipt_lines.order_item_id as item_id, SUM(order_return_receipt_lines.received_quantity) as qty')
            ->pluck('qty', 'item_id');

        $returned = [];
        foreach ($rows as $itemId => $qty) {
            $returned[(int) $itemId] = (int) $qty;
        }

        return $returned;
    }

    /**
     * @return Collection<int, OrderDeliveryOutcome>
     */
    private function activeRedeliveries(OrderDeliveryOutcome $failed): Collection
    {
        $voided = OrderDeliveryOutcome::query()
            ->select('corrects_outcome_id')
            ->where('business_id', $failed->business_id)
            ->where('order_id', $failed->order_id)
            ->where('outcome', DeliveryOutcome::Voided->value);

        return OrderDeliveryOutcome::query()
            ->where('business_id', $failed->business_id)
            ->where('order_id', $failed->order_id)
            ->where('outcome', DeliveryOutcome::Redelivered->value)
            ->where('corrects_outcome_id', $failed->id)
            ->whereNotIn('id', $voided)
            ->with('lines')
            ->get();
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return array<int, int>
     */
    private function allAwaiting(Collection $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $awaiting = $item->awaitingDeliveryOutcomeQuantity();
            if ($awaiting > 0) {
                $quantities[(int) $item->id] = $awaiting;
            }
        }

        return $quantities;
    }

    /**
     * @param  ?array<int, int>  $requested
     */
    private function replay(OrderDeliveryOutcome $existing, Order $order, DeliveryOutcome $outcome, ?array $requested, ?int $correctsOutcomeId = null): OrderDeliveryOutcome
    {
        $existing->loadMissing('lines');

        $existingLines = [];
        foreach ($existing->lines as $line) {
            $existingLines[(int) $line->order_item_id] = (int) $line->quantity;
        }
        ksort($existingLines);

        $existingTarget = $existing->corrects_outcome_id === null ? null : (int) $existing->corrects_outcome_id;

        if ((int) $existing->order_id !== (int) $order->id
            || $existing->outcome !== $outcome
            || $existingTarget !== $correctsOutcomeId
            || ($requested !== null && $existingLines !== $requested)) {
            throw new DeliveryOutcomeException('idempotency_conflict', 'This submission key was already used for a different delivery outcome.');
        }

        return $existing;
    }

    private function findByKey(Business $business, string $key): ?OrderDeliveryOutcome
    {
        return OrderDeliveryOutcome::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $key)
            ->with('lines')
            ->first();
    }

    /**
     * @return array<int, int> order_item_id => quantity (ascending by id)
     */
    private function normalizeLines(mixed $lines): array
    {
        if (! is_array($lines) || $lines === []) {
            throw new DeliveryOutcomeException('lines_required', 'Enter a quantity for at least one line.');
        }

        $normalized = [];

        foreach ($lines as $line) {
            $itemId = is_array($line) ? ($line['order_item_id'] ?? null) : null;
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;

            if (! $this->isPositiveInt($itemId)) {
                throw new DeliveryOutcomeException('invalid_line', 'Delivery line order item is invalid.');
            }

            if (! $this->isPositiveInt($quantity)) {
                throw new DeliveryOutcomeException('invalid_quantity', 'Delivery quantity must be a positive whole number.');
            }

            $itemId = (int) $itemId;
            $normalized[$itemId] = ($normalized[$itemId] ?? 0) + (int) $quantity;
        }

        ksort($normalized);

        return $normalized;
    }

    private function isPositiveInt(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0;
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : mb_substr($normalized, 0, $max);
    }
}
