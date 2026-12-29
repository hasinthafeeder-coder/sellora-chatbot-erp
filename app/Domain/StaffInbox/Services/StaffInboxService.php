<?php

namespace App\Domain\StaffInbox\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use App\Domain\StaffInbox\Enums\StaffInboxItemStatus;
use App\Domain\StaffInbox\Enums\StaffInboxItemType;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Durable staff inbox. Persistence must not depend on outbound delivery.
 *
 * Outbound WhatsApp/email remains disabled (Task 32 Decision 12).
 */
class StaffInboxService
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function openOrReuse(
        Business $business,
        StaffInboxItemType $type,
        string $subjectType,
        int $subjectId,
        string $reason,
        ?string $summary = null,
        array $context = [],
        ?Order $order = null,
        ?int $conversationId = null,
        ?User $actor = null,
    ): StaffInboxItem {
        $existing = StaffInboxItem::query()
            ->where('business_id', $business->id)
            ->where('type', $type->value)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('reason', $reason)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use (
                $business,
                $type,
                $subjectType,
                $subjectId,
                $reason,
                $summary,
                $context,
                $order,
                $conversationId,
                $actor,
            ): StaffInboxItem {
                return StaffInboxItem::query()->create([
                    'business_id' => $business->id,
                    'type' => $type->value,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'reason' => $reason,
                    'status' => StaffInboxItemStatus::Open->value,
                    'conversation_id' => $conversationId ?? $order?->conversation_id,
                    'order_id' => $order?->id,
                    'created_by_user_id' => $actor?->id,
                    'summary' => $summary,
                    'context' => $context === [] ? null : $context,
                    'outbound_delivery_status' => 'disabled',
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $reloaded = StaffInboxItem::query()
                ->where('business_id', $business->id)
                ->where('type', $type->value)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->where('reason', $reason)
                ->first();

            if ($reloaded === null) {
                throw new \RuntimeException('Staff inbox dedup race could not be resolved.');
            }

            return $reloaded;
        }
    }

    /**
     * Bank-transfer evidence awaiting staff review (Task 32 Decision 9/12).
     * Deduplicated per payment record. Outbound notification stays disabled.
     */
    public function recordPaymentReview(
        Business $business,
        Order $order,
        int $paymentId,
        ?User $actor = null,
    ): StaffInboxItem {
        return $this->openOrReuse(
            business: $business,
            type: StaffInboxItemType::PaymentReview,
            subjectType: 'order_payment',
            subjectId: $paymentId,
            reason: 'bank_transfer_evidence',
            summary: 'Order #'.$order->id.' has bank-transfer evidence awaiting review.',
            context: ['order_id' => (int) $order->id, 'payment_id' => $paymentId],
            order: $order,
            conversationId: $order->conversation_id !== null ? (int) $order->conversation_id : null,
            actor: $actor,
        );
    }

    /**
     * Feeder delivery report that needs staff review (unmatched order, reported
     * cancellation, or an outcome that failed validation). Deduplicated per event.
     * Never changes order, stock or delivery state.
     */
    public function recordFeederDeliveryReview(
        Business $business,
        int $feederWebhookEventId,
        string $reason,
        string $summary,
        array $context = [],
        ?Order $order = null,
    ): StaffInboxItem {
        return $this->openOrReuse(
            business: $business,
            type: StaffInboxItemType::DeliveryReview,
            subjectType: 'feeder_webhook_event',
            subjectId: $feederWebhookEventId,
            reason: mb_substr($reason, 0, 64),
            summary: $summary,
            context: $context + ['feeder_webhook_event_id' => $feederWebhookEventId],
            order: $order,
            conversationId: $order?->conversation_id !== null ? (int) $order->conversation_id : null,
            actor: null,
        );
    }

    /**
     * A delivery correction that staff must review (for example one that changes
     * the basis of an already-sent conversion). Deduplicated per outcome and reason.
     * Never changes order, stock, delivery or conversion state.
     *
     * @param  array<string, mixed>  $context
     */
    public function recordDeliveryCorrectionReview(
        Business $business,
        Order $order,
        int $outcomeId,
        string $reason,
        string $summary,
        array $context = [],
        ?User $actor = null,
    ): StaffInboxItem {
        return $this->openOrReuse(
            business: $business,
            type: StaffInboxItemType::DeliveryReview,
            subjectType: 'order_delivery_outcome',
            subjectId: $outcomeId,
            reason: mb_substr($reason, 0, 64),
            summary: $summary,
            context: $context + ['order_delivery_outcome_id' => $outcomeId],
            order: $order,
            conversationId: $order->conversation_id !== null ? (int) $order->conversation_id : null,
            actor: $actor,
        );
    }

    /**
     * Resolve any open inbox item for a subject (tenant-scoped). Idempotent.
     */
    public function resolveForSubject(
        Business $business,
        StaffInboxItemType $type,
        string $subjectType,
        int $subjectId,
        ?User $actor = null,
    ): void {
        StaffInboxItem::query()
            ->where('business_id', $business->id)
            ->where('type', $type->value)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('status', '!=', StaffInboxItemStatus::Resolved->value)
            ->update([
                'status' => StaffInboxItemStatus::Resolved->value,
                'resolved_by_user_id' => $actor?->id,
                'resolved_at' => now(),
            ]);
    }

    /**
     * @param  list<array{product_variant_id: int, sku?: ?string, ordered: int, available: int}>  $shortfalls
     */
    public function recordInsufficientStockForConfirm(
        Business $business,
        Order $order,
        array $shortfalls,
        ?User $actor = null,
    ): StaffInboxItem {
        return $this->openOrReuse(
            business: $business,
            type: StaffInboxItemType::InsufficientStockConfirm,
            subjectType: 'order',
            subjectId: (int) $order->id,
            reason: 'insufficient_stock',
            summary: 'Order #'.$order->id.' cannot be confirmed: insufficient stock on one or more lines.',
            context: ['shortfalls' => $shortfalls],
            order: $order,
            conversationId: $order->conversation_id !== null ? (int) $order->conversation_id : null,
            actor: $actor,
        );
    }
}
