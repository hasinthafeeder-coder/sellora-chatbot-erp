<?php

namespace App\Domain\FollowUps\Services;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Services\ChatbotAutomationGate;
use App\Domain\Chatbot\Services\PlatformOutboundRouter;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Enums\FollowUpStatus;
use App\Domain\FollowUps\Models\ConversationFollowUp;
use App\Domain\FollowUps\Models\ConversationFollowUpSetting;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Safe abandoned-conversation follow-up scheduling and dispatch.
 *
 * Never invents scarcity, discounts, or urgency. Respects opt-out, order state,
 * human handover, working hours, Meta messaging windows (via outbound dispatcher),
 * and the Task 32 lifecycle outbound kill-switch. Idempotent via durable keys + locks.
 *
 * FollowUpStatus::Sent means the customer-visible message was persisted and handed
 * to the outbound router (or intentionally recorded as local-only). Delivery truth
 * lives on Message.delivery_status / provider_message_id — never claimed here.
 */
class ConversationFollowUpService
{
    public function __construct(
        private readonly FollowUpSettingsService $settings,
        private readonly PlatformOutboundRouter $outbound,
        private readonly ModuleEntitlementService $entitlements,
        private readonly ChatbotAutomationGate $automationGate,
    ) {}

    public function markCustomerActivity(Conversation $conversation): void
    {
        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'follow_up_eligible_at' => now(),
        ])->save();

        $this->cancelScheduled(
            $conversation,
            'customer_replied',
        );
    }

    public function cancelForOrder(Conversation $conversation): void
    {
        $business = Business::query()->find($conversation->business_id);
        if ($business === null) {
            return;
        }

        $setting = $this->settings->forBusiness($business);
        if (! $setting->cancel_on_order) {
            return;
        }

        $this->cancelScheduled($conversation, 'order_created');
    }

    public function cancelScheduled(Conversation $conversation, string $reason): int
    {
        return ConversationFollowUp::query()
            ->where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->where('status', FollowUpStatus::Scheduled->value)
            ->update([
                'status' => FollowUpStatus::Cancelled->value,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'updated_at' => now(),
            ]);
    }

    public function lifecycleOutboundEnabled(): bool
    {
        return (bool) config('sellora.notifications.order_lifecycle_outbound_enabled', false);
    }

    /**
     * Schedule the next eligible follow-up for a conversation (if any).
     */
    public function scheduleIfEligible(Conversation $conversation, ?CarbonImmutable $now = null): ?ConversationFollowUp
    {
        $business = Business::query()->find($conversation->business_id);
        if ($business === null) {
            return null;
        }

        $setting = $this->settings->forBusiness($business);
        if (! $setting->is_enabled || ! $this->entitlements->isEnabled($business, BusinessModule::Chatbot)) {
            return null;
        }

        if (! $this->automationGate->allowsAutomaticMessages((int) $business->id)) {
            return null;
        }

        if ($conversation->follow_up_opt_out || $conversation->isInternalStaffChannel()) {
            return null;
        }

        if (! $conversation->allowsAutomaticAiReplies()) {
            return null;
        }

        if ($this->hasOpenOrder($conversation)) {
            return null;
        }

        $existingScheduled = ConversationFollowUp::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', FollowUpStatus::Scheduled->value)
            ->first();

        if ($existingScheduled !== null) {
            return $existingScheduled;
        }

        $sentOrScheduled = ConversationFollowUp::query()
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', [
                FollowUpStatus::Scheduled->value,
                FollowUpStatus::Sent->value,
            ])
            ->count();

        if ($sentOrScheduled >= (int) $setting->max_follow_ups) {
            return null;
        }

        $anchor = $conversation->follow_up_eligible_at
            ?? $conversation->last_customer_inbound_at
            ?? $conversation->last_message_at
            ?? now();

        $sequence = $sentOrScheduled + 1;
        $scheduledAt = CarbonImmutable::parse($anchor)
            ->addMinutes((int) $setting->delay_minutes);

        $now ??= CarbonImmutable::now($business->timezone ?: 'Asia/Colombo');
        if ($scheduledAt->lessThan($now)) {
            $scheduledAt = $now;
        }

        $scheduledAt = $this->alignToWorkingHours($scheduledAt, $setting, $business->timezone ?: 'Asia/Colombo');

        $idempotencyKey = sprintf(
            'followup:%d:%d:%d',
            (int) $conversation->business_id,
            (int) $conversation->id,
            $sequence,
        );

        return ConversationFollowUp::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'business_id' => $conversation->business_id,
                'conversation_id' => $conversation->id,
                'sequence' => $sequence,
                'status' => FollowUpStatus::Scheduled->value,
                'scheduled_at' => $scheduledAt,
            ],
        );
    }

    /**
     * Scan recently idle conversations for one business and schedule follow-ups.
     */
    public function scanBusiness(Business $business, ?CarbonImmutable $now = null): int
    {
        $setting = $this->settings->forBusiness($business);
        if (! $setting->is_enabled || ! $this->entitlements->isEnabled($business, BusinessModule::Chatbot)) {
            return 0;
        }

        if (! $this->automationGate->allowsAutomaticMessages((int) $business->id)) {
            return 0;
        }

        $now ??= CarbonImmutable::now($business->timezone ?: 'Asia/Colombo');
        $cutoff = $now->subMinutes((int) $setting->delay_minutes);

        $conversations = Conversation::query()
            ->where('business_id', $business->id)
            ->where('follow_up_opt_out', false)
            ->where('status', ConversationStatus::AiHandling->value)
            ->whereNotNull('last_customer_inbound_at')
            ->where('last_customer_inbound_at', '<=', $cutoff)
            ->whereNotNull('platform_connection_id')
            ->orderBy('id')
            ->limit(100)
            ->get();

        $created = 0;
        foreach ($conversations as $conversation) {
            $followUp = $this->scheduleIfEligible($conversation, $now);
            if ($followUp !== null && $followUp->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    public function dispatchDue(ConversationFollowUp $followUp): ConversationFollowUp
    {
        $queueMessageId = null;

        $result = DB::transaction(function () use ($followUp, &$queueMessageId): ConversationFollowUp {
            /** @var ConversationFollowUp $locked */
            $locked = ConversationFollowUp::query()
                ->whereKey($followUp->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== FollowUpStatus::Scheduled) {
                return $locked;
            }

            $conversation = Conversation::query()
                ->whereKey($locked->conversation_id)
                ->lockForUpdate()
                ->first();

            if ($conversation === null || (int) $conversation->business_id !== (int) $locked->business_id) {
                return $this->cancelLocked($locked, 'conversation_missing');
            }

            $business = Business::query()->find($locked->business_id);
            $setting = $business !== null ? $this->settings->forBusiness($business) : null;

            if ($setting === null || ! $setting->is_enabled) {
                return $this->skip($locked, 'follow_ups_disabled');
            }

            if (! $this->entitlements->isEnabled($business, BusinessModule::Chatbot)) {
                return $this->skip($locked, 'chatbot_module_disabled');
            }

            if (! $this->automationGate->allowsAutomaticMessages((int) $locked->business_id)) {
                return $this->skip($locked, 'chatbot_not_active');
            }

            if ($conversation->follow_up_opt_out) {
                return $this->cancelLocked($locked, 'opt_out');
            }

            if (! $conversation->allowsAutomaticAiReplies()) {
                return $this->cancelLocked($locked, 'human_handover');
            }

            if ($this->hasOpenOrder($conversation) && ($setting->cancel_on_order ?? true)) {
                return $this->cancelLocked($locked, 'order_created');
            }

            if (
                $conversation->last_customer_inbound_at !== null
                && $locked->created_at !== null
                && $conversation->last_customer_inbound_at->greaterThan($locked->created_at)
            ) {
                return $this->cancelLocked($locked, 'customer_replied');
            }

            $outboundEnabled = $this->lifecycleOutboundEnabled();
            $template = $setting->resolvedTemplate();

            try {
                $message = Message::query()->create([
                    'conversation_id' => $conversation->id,
                    'role' => 'assistant',
                    'content' => $template,
                    'visibility' => MessageVisibility::Customer->value,
                    'delivery_status' => $outboundEnabled
                        ? MessageDeliveryStatus::Queued->value
                        : MessageDeliveryStatus::LocalOnly->value,
                    'delivery_error' => $outboundEnabled
                        ? null
                        : 'External follow-up send blocked: SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED is false.',
                    'auto_reply' => true,
                    'metadata' => [
                        'follow_up_id' => $locked->id,
                        'follow_up_sequence' => $locked->sequence,
                        'automated_follow_up' => true,
                        'lifecycle_outbound_enabled' => $outboundEnabled,
                        'claims' => [],
                    ],
                ]);

                $conversation->forceFill(['last_message_at' => now()])->save();

                if (! $outboundEnabled) {
                    // Persist audit message locally; do not retry or claim provider delivery.
                    $locked->status = FollowUpStatus::Skipped;
                    $locked->cancel_reason = 'outbound_kill_switch';
                    $locked->cancelled_at = now();
                    $locked->sent_message_id = $message->id;
                    $locked->last_error = 'External dispatch blocked by order lifecycle outbound kill-switch.';
                    $locked->save();

                    return $locked->refresh();
                }

                $locked->status = FollowUpStatus::Sent;
                $locked->sent_at = now();
                $locked->sent_message_id = $message->id;
                $locked->last_error = null;
                $locked->save();

                $queueMessageId = (int) $message->id;

                return $locked->refresh();
            } catch (Throwable $exception) {
                Log::warning('conversation_follow_up_dispatch_failed', [
                    'follow_up_id' => $locked->id,
                    'business_id' => $locked->business_id,
                    'error' => $exception->getMessage(),
                ]);

                $locked->status = FollowUpStatus::Failed;
                $locked->last_error = $exception->getMessage();
                $locked->save();

                return $locked->refresh();
            }
        });

        if ($queueMessageId !== null) {
            try {
                $message = Message::query()->find($queueMessageId);
                if ($message !== null) {
                    // Outside DB transaction: queue/HTTP must not hold locks.
                    // Delivery confirmation remains on the message row from the provider path.
                    $this->outbound->queueIfApplicable($message, async: true);
                    $message = $message->fresh();

                    if ($message !== null && $message->delivery_error) {
                        $result->forceFill([
                            'last_error' => 'Outbound handoff: '.$message->delivery_error
                                .' (message delivery_status='.$message->delivery_status?->value.')',
                        ])->save();
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('conversation_follow_up_outbound_queue_failed', [
                    'follow_up_id' => $result->id,
                    'message_id' => $queueMessageId,
                    'error' => $exception->getMessage(),
                ]);

                $result->forceFill([
                    'last_error' => 'Outbound queue failed: '.$exception->getMessage(),
                ])->save();
            }
        }

        return $result->fresh();
    }

    public function processDueBatch(int $limit = 50): int
    {
        $due = ConversationFollowUp::query()
            ->where('status', FollowUpStatus::Scheduled->value)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get();

        $processed = 0;
        foreach ($due as $followUp) {
            $this->dispatchDue($followUp);
            $processed++;
        }

        return $processed;
    }

    private function hasOpenOrder(Conversation $conversation): bool
    {
        return Order::query()
            ->where('business_id', $conversation->business_id)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', [
                OrderStatus::Draft->value,
                OrderStatus::Proposed->value,
                OrderStatus::Confirmed->value,
            ])
            ->exists();
    }

    private function cancelLocked(ConversationFollowUp $locked, string $reason): ConversationFollowUp
    {
        $locked->status = FollowUpStatus::Cancelled;
        $locked->cancelled_at = now();
        $locked->cancel_reason = $reason;
        $locked->save();

        return $locked->refresh();
    }

    private function skip(ConversationFollowUp $locked, string $reason): ConversationFollowUp
    {
        $locked->status = FollowUpStatus::Skipped;
        $locked->cancel_reason = $reason;
        $locked->cancelled_at = now();
        $locked->save();

        return $locked->refresh();
    }

    private function alignToWorkingHours(
        CarbonImmutable $scheduledAt,
        ConversationFollowUpSetting $setting,
        string $timezone,
    ): CarbonImmutable {
        $start = $setting->working_hours_start;
        $end = $setting->working_hours_end;

        if ($start === null || $end === null) {
            return $scheduledAt->timezone($timezone);
        }

        $local = $scheduledAt->timezone($timezone);
        [$startH, $startM] = array_map('intval', explode(':', $start));
        [$endH, $endM] = array_map('intval', explode(':', $end));

        $windowStart = $local->setTime($startH, $startM);
        $windowEnd = $local->setTime($endH, $endM);

        if ($windowEnd->lessThanOrEqualTo($windowStart)) {
            return $local;
        }

        if ($local->lessThan($windowStart)) {
            return $windowStart;
        }

        if ($local->greaterThanOrEqualTo($windowEnd)) {
            return $windowStart->addDay();
        }

        return $local;
    }
}
