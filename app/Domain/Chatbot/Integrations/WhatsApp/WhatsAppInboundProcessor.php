<?php

namespace App\Domain\Chatbot\Integrations\WhatsApp;

use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes WhatsApp inbound messages and status notifications after durable accept.
 */
class WhatsAppInboundProcessor
{
    public function __construct(
        private readonly PlatformConversationResolver $conversations,
        private readonly ConversationManager $conversationManager,
        private readonly WhatsAppOutboundDispatcher $outbound,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function processStatusesOnly(array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $statuses = data_get($change, 'value.statuses');
                if (! is_array($statuses)) {
                    continue;
                }
                foreach ($statuses as $status) {
                    if (! is_array($status) || blank($status['id'] ?? null) || blank($status['status'] ?? null)) {
                        continue;
                    }

                    $errorMessage = null;
                    $errors = $status['errors'] ?? null;
                    if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
                        $errorMessage = (string) ($errors[0]['title'] ?? $errors[0]['message'] ?? 'Provider failed status');
                    }

                    $this->outbound->applyProviderStatus(
                        (string) $status['id'],
                        (string) $status['status'],
                        $errorMessage,
                    );
                }
            }
        }
    }

    public function processInboundMessages(PlatformWebhookEvent $event, PlatformConnection $connection): void
    {
        $payload = is_array($event->payload) ? $event->payload : [];

        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }

                $value = $change['value'] ?? [];
                if (! is_array($value)) {
                    continue;
                }

                $messages = $value['messages'] ?? [];
                if (! is_array($messages) || $messages === []) {
                    continue;
                }

                $contacts = $value['contacts'] ?? [];
                $contactName = is_array($contacts) ? (string) data_get($contacts, '0.profile.name', '') : '';

                foreach ($messages as $message) {
                    if (! is_array($message)) {
                        continue;
                    }

                    $from = (string) ($message['from'] ?? '');
                    if ($from === '') {
                        continue;
                    }

                    $providerMessageId = isset($message['id']) ? (string) $message['id'] : null;
                    $type = (string) ($message['type'] ?? 'unknown');

                    $conversation = $this->conversations->findOrCreateForInbound(
                        $connection,
                        externalThreadId: $from,
                        customerName: $contactName !== '' ? $contactName : null,
                        customerPhone: $from,
                    );

                    if ($conversation->isInternalStaffChannel()) {
                        continue;
                    }

                    if ($providerMessageId !== null && $this->inboundAlreadyPersisted($providerMessageId)) {
                        continue;
                    }

                    $text = data_get($message, 'text.body');
                    if ($type === 'text' && is_string($text) && trim($text) !== '') {
                        $this->handleTextInbound(
                            $event,
                            $connection,
                            $conversation,
                            trim($text),
                            $providerMessageId,
                        );
                        continue;
                    }

                    $this->persistUnsupportedInbound(
                        $conversation,
                        $event,
                        $providerMessageId,
                        $type,
                    );
                }
            }
        }
    }

    private function handleTextInbound(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        Conversation $conversation,
        string $text,
        ?string $providerMessageId,
    ): void {
        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        $canAutoReply = $conversation->allowsAutomaticAiReplies()
            && $connection->allowsOutboundDispatch();

        if (! $canAutoReply) {
            $this->persistCustomerMessage(
                $conversation,
                $text,
                $providerMessageId,
                $event->id,
                extraMeta: [
                    'ai_suppressed' => true,
                    'conversation_status' => $conversation->status?->value,
                    'outbound_enabled' => $connection->allowsOutboundDispatch(),
                ],
            );

            return;
        }

        try {
            $assistant = $this->conversationManager->handleCustomerMessage(
                $conversation->fresh(),
                $text,
                source: 'whatsapp_webhook',
                inboundMeta: [
                    'provider_message_id' => $providerMessageId,
                    'webhook_event_id' => $event->id,
                ],
            );
        } catch (Throwable $e) {
            Log::warning('whatsapp_inbound_ai_failed', [
                'conversation_id' => $conversation->id,
                'webhook_event_id' => $event->id,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            // Customer message may already be stored by ConversationManager; ensure provider id.
            if ($providerMessageId !== null) {
                $customer = $conversation->messages()
                    ->where('role', 'customer')
                    ->orderByDesc('id')
                    ->first();
                if ($customer !== null && blank($customer->provider_message_id)) {
                    $customer->provider_message_id = $providerMessageId;
                    $customer->save();
                }
            }

            return;
        }

        // Ensure inbound provider id on the latest customer message.
        if ($providerMessageId !== null) {
            $customer = $conversation->messages()
                ->where('role', 'customer')
                ->orderByDesc('id')
                ->first();
            if ($customer !== null && blank($customer->provider_message_id)) {
                try {
                    $customer->provider_message_id = $providerMessageId;
                    $customer->save();
                } catch (QueryException) {
                    // Duplicate provider id — inbound already linked.
                }
            }
        }

        if (in_array($assistant->role, ['assistant', 'system'], true)
            && $assistant->visibility === MessageVisibility::Customer
            && $assistant->role === 'assistant') {
            $assistant->auto_reply = true;
            $assistant->save();
            $this->outbound->queueIfApplicable($assistant->fresh());
        }
    }

    /**
     * @param  array<string, mixed>  $extraMeta
     */
    private function persistCustomerMessage(
        Conversation $conversation,
        string $text,
        ?string $providerMessageId,
        int $webhookEventId,
        array $extraMeta = [],
    ): Message {
        try {
            return DB::transaction(function () use ($conversation, $text, $providerMessageId, $webhookEventId, $extraMeta): Message {
                if ($providerMessageId !== null && $this->inboundAlreadyPersisted($providerMessageId)) {
                    return Message::query()->where('provider_message_id', $providerMessageId)->firstOrFail();
                }

                return $conversation->messages()->create([
                    'role' => 'customer',
                    'visibility' => MessageVisibility::Customer,
                    'content' => $text,
                    'provider_message_id' => $providerMessageId,
                    'delivery_status' => MessageDeliveryStatus::LocalOnly,
                    'metadata' => array_merge([
                        'source' => 'whatsapp_webhook',
                        'webhook_event_id' => $webhookEventId,
                    ], $extraMeta),
                ]);
            });
        } catch (QueryException $e) {
            if ($providerMessageId !== null) {
                $existing = Message::query()->where('provider_message_id', $providerMessageId)->first();
                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    private function persistUnsupportedInbound(
        Conversation $conversation,
        PlatformWebhookEvent $event,
        ?string $providerMessageId,
        string $type,
    ): void {
        if ($providerMessageId !== null && $this->inboundAlreadyPersisted($providerMessageId)) {
            return;
        }

        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        try {
            $conversation->messages()->create([
                'role' => 'system',
                'visibility' => MessageVisibility::Internal,
                'content' => 'Unsupported WhatsApp inbound type: '.$type.'. Pending media/transcription support.',
                'provider_message_id' => $providerMessageId,
                'delivery_status' => MessageDeliveryStatus::LocalOnly,
                'metadata' => [
                    'source' => 'whatsapp_webhook',
                    'webhook_event_id' => $event->id,
                    'unsupported_inbound_type' => $type,
                    'pending_processing' => true,
                ],
            ]);
        } catch (QueryException) {
            // Duplicate provider id — ignore.
        }
    }

    private function inboundAlreadyPersisted(string $providerMessageId): bool
    {
        return Message::query()->where('provider_message_id', $providerMessageId)->exists();
    }
}
