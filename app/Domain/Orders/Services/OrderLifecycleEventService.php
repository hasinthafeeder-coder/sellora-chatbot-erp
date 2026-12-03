<?php

namespace App\Domain\Orders\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OutboundDeliveryStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderLifecycleEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Task 32 Phase F - persists order lifecycle events (Decision 12).
 *
 * - Persists only. This service never sends WhatsApp/email and never
 *   dispatches outbound jobs; no outbound dispatcher exists in this release.
 * - `outbound_delivery_status` is `disabled` unless
 *   `sellora.notifications.order_lifecycle_outbound_enabled` is true, in which
 *   case it is `pending` (still nothing is dispatched here).
 * - Best-effort: callers invoke this AFTER the domain transaction committed.
 *   A failed insert is logged (no payload/secrets) and swallowed so money,
 *   stock and order state are never rolled back by an event failure.
 * - Persistence runs in a nested DB transaction (savepoint) so a failed
 *   insert on PostgreSQL cannot abort an outer connection/transaction
 *   (RefreshDatabase tests or accidental in-transaction callers).
 */
class OrderLifecycleEventService
{
    /**
     * Payload keys that must never be persisted into an event.
     *
     * @var list<string>
     */
    private const FORBIDDEN_PAYLOAD_KEYS = [
        'token', 'secret', 'password', 'access_token', 'api_key',
        'evidence_path', 'evidence_original_name', 'authorization',
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(
        Business $business,
        OrderLifecycleEventType|string $eventType,
        ?Order $order = null,
        array $payload = [],
        ?User $actor = null,
        ?int $conversationId = null,
        ?int $staffInboxItemId = null,
    ): ?OrderLifecycleEvent {
        $type = $eventType instanceof OrderLifecycleEventType ? $eventType->value : $eventType;

        try {
            if ($order !== null && (int) $order->business_id !== (int) $business->id) {
                throw new \InvalidArgumentException('Order does not belong to this business.');
            }

            $safe = $this->sanitize($payload);

            return DB::transaction(function () use (
                $business,
                $order,
                $type,
                $safe,
                $actor,
                $conversationId,
                $staffInboxItemId,
            ): OrderLifecycleEvent {
                return OrderLifecycleEvent::query()->create([
                    'business_id' => $business->id,
                    'order_id' => $order?->id,
                    'conversation_id' => $conversationId ?? $order?->conversation_id,
                    'staff_inbox_item_id' => $staffInboxItemId,
                    'event_type' => $type,
                    'payload' => $safe === [] ? null : $safe,
                    'outbound_delivery_status' => $this->outboundStatus()->value,
                    'created_by_user_id' => $actor?->id,
                ]);
            });
        } catch (Throwable $exception) {
            Log::warning('Order lifecycle event could not be recorded.', [
                'event_type' => $type,
                'business_id' => $business->id,
                'order_id' => $order?->id,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    public function outboundEnabled(): bool
    {
        return (bool) config('sellora.notifications.order_lifecycle_outbound_enabled', false);
    }

    private function outboundStatus(): OutboundDeliveryStatus
    {
        return $this->outboundEnabled()
            ? OutboundDeliveryStatus::Pending
            : OutboundDeliveryStatus::Disabled;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitize(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_PAYLOAD_KEYS, true)) {
                continue;
            }

            $clean[$key] = is_array($value) ? $this->sanitize($value) : $value;
        }

        return $clean;
    }
}
