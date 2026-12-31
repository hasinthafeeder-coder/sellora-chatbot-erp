<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\WhatsAppMessageCost;
use App\Domain\Conversations\Models\Message;
use Illuminate\Support\Facades\Log;

/**
 * Records Meta WhatsApp pricing from status webhooks, scoped to the connection tenant.
 *
 * Meta reports billable classification, not a money amount. Duplicate statuses
 * update the same provider_message_id row and never move it across tenants.
 */
class WhatsAppMessageCostRecorder
{
    /**
     * @param  array<string, mixed>|null  $pricing
     */
    public function recordFromStatus(
        PlatformConnection $connection,
        Message $message,
        string $providerStatus,
        ?array $pricing,
    ): ?WhatsAppMessageCost {
        if ($pricing === null || $pricing === []) {
            return null;
        }

        $providerMessageId = trim((string) $message->provider_message_id);
        if ($providerMessageId === '') {
            return null;
        }

        $message->loadMissing('conversation');
        $businessId = (int) $connection->business_id;
        if ($message->conversation === null || (int) $message->conversation->business_id !== $businessId) {
            Log::warning('whatsapp_message_cost_tenant_mismatch', [
                'business_id' => $businessId,
                'message_id' => $message->id,
                'provider_message_id' => $providerMessageId,
            ]);

            return null;
        }

        $existing = WhatsAppMessageCost::query()
            ->where('provider_message_id', $providerMessageId)
            ->first();

        if ($existing !== null && (int) $existing->business_id !== $businessId) {
            Log::warning('whatsapp_message_cost_provider_id_conflict', [
                'business_id' => $businessId,
                'provider_message_id' => $providerMessageId,
            ]);

            return null;
        }

        $type = $this->nullableString($pricing['type'] ?? null, 64);
        $category = $this->nullableString($pricing['category'] ?? null, 64);

        $attributes = [
            'business_id' => $businessId,
            'message_id' => $message->id,
            'platform_connection_id' => $connection->id,
            'billable' => $this->resolveBillable($pricing, $type),
            'pricing_model' => $this->nullableString($pricing['pricing_model'] ?? null, 16),
            'pricing_type' => $type,
            'pricing_category' => $category,
            'pricing_subtype' => $this->nullableString($pricing['subtype'] ?? null, 64),
            'provider_status' => mb_substr(strtolower($providerStatus), 0, 32),
            'recorded_at' => $existing?->recorded_at ?? now(),
        ];

        if ($existing !== null) {
            $existing->fill($attributes);
            $existing->save();

            return $existing->refresh();
        }

        return WhatsAppMessageCost::query()->create(array_merge($attributes, [
            'provider_message_id' => $providerMessageId,
        ]));
    }

    /**
     * @return array{
     *     recorded: int,
     *     billable: int,
     *     free: int,
     *     unknown: int,
     *     by_category: array<string, int>
     * }
     */
    public function overviewForBusiness(Business $business): array
    {
        $rows = WhatsAppMessageCost::query()
            ->where('business_id', $business->id)
            ->get(['billable', 'pricing_category']);

        $byCategory = [];
        $billable = 0;
        $free = 0;
        $unknown = 0;

        foreach ($rows as $row) {
            if ($row->billable === true) {
                $billable++;
            } elseif ($row->billable === false) {
                $free++;
            } else {
                $unknown++;
            }

            $category = trim((string) $row->pricing_category);
            if ($category !== '') {
                $byCategory[$category] = ($byCategory[$category] ?? 0) + 1;
            }
        }

        ksort($byCategory);

        return [
            'recorded' => $rows->count(),
            'billable' => $billable,
            'free' => $free,
            'unknown' => $unknown,
            'by_category' => $byCategory,
        ];
    }

    /**
     * @param  array<string, mixed>  $pricing
     */
    private function resolveBillable(array $pricing, ?string $type): ?bool
    {
        $normalized = strtolower((string) $type);

        if ($normalized === 'regular') {
            return true;
        }

        if (in_array($normalized, [
            'free_customer_service',
            'free_entry_point',
            'free_group_customer_service',
        ], true)) {
            return false;
        }

        if (array_key_exists('billable', $pricing)) {
            return filter_var($pricing['billable'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }

        return null;
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $max);
    }
}
