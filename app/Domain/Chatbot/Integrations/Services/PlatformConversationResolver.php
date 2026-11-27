<?php

namespace App\Domain\Chatbot\Integrations\Services;

use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Maps a verified platform connection + external thread id to a Sellora conversation.
 *
 * Tenant comes only from the trusted platform_connections row.
 * Internal/staff web chats (no platform_connection_id) stay distinct.
 */
class PlatformConversationResolver
{
    public function findOrCreateForInbound(
        PlatformConnection $connection,
        string $externalThreadId,
        ?string $customerName = null,
        ?string $customerPhone = null,
    ): Conversation {
        if (! $connection->isSuccessfullyConnected()) {
            throw new InvalidArgumentException('Platform connection is not active.');
        }

        $externalThreadId = trim($externalThreadId);
        if ($externalThreadId === '') {
            throw new InvalidArgumentException('External thread identifier is required.');
        }

        return DB::transaction(function () use ($connection, $externalThreadId, $customerName, $customerPhone): Conversation {
            /** @var Conversation|null $existing */
            $existing = Conversation::query()
                ->where('business_id', $connection->business_id)
                ->where('platform_connection_id', $connection->id)
                ->where('channel', $connection->platform->value)
                ->where('external_id', $externalThreadId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $updates = [];
                if ($customerName && blank($existing->customer_name)) {
                    $updates['customer_name'] = $customerName;
                }
                if ($customerPhone && blank($existing->customer_phone)) {
                    $updates['customer_phone'] = $customerPhone;
                }
                if ($updates !== []) {
                    $existing->fill($updates)->save();
                }

                return $existing->refresh();
            }

            return Conversation::query()->create([
                'business_id' => $connection->business_id,
                'channel' => $connection->platform->value,
                'external_id' => $externalThreadId,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'status' => ConversationStatus::AiHandling,
                'needs_human' => false,
                'platform_connection_id' => $connection->id,
                'last_message_at' => now(),
            ])->refresh();
        });
    }
}
