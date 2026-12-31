<?php

namespace App\Domain\Chatbot\Integrations\Meta\PageMessaging;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Jobs\DispatchMetaPageOutboundMessage;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\ChatbotAutomationGate;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues and dispatches Messenger / Instagram Page Messaging outbound text.
 *
 * Persist intent (queued) before HTTP. Mark submitted before the provider call.
 * Provider message_id => accepted — not delivered.
 */
class MetaPageMessagingOutboundDispatcher
{
    private const HUMAN_CONTROL_REASON = 'Automatic reply cancelled — conversation is under human control or resolved.';

    public function __construct(
        private readonly MetaPageMessagingApiClient $client,
        private readonly MetaPageMessagingWindow $window,
        private readonly ModuleEntitlementService $entitlements,
        private readonly ChatbotAutomationGate $automationGate,
    ) {}

    public function queueIfApplicable(Message $message, bool $async = true): Message
    {
        $message->loadMissing('conversation.platformConnection');
        $conversation = $message->conversation;

        if ($conversation === null || $conversation->isInternalStaffChannel()) {
            return $this->markLocalOnly($message, 'Internal staff/web conversation — not sent externally.');
        }

        if ($message->visibility !== MessageVisibility::Customer) {
            return $this->markLocalOnly($message, 'Internal visibility — never dispatched externally.');
        }

        if (data_get($message->metadata, 'internal_note')) {
            return $this->markLocalOnly($message, 'Internal note — never dispatched externally.');
        }

        if (! in_array($conversation->channel, [
            PlatformIdentifier::FacebookMessenger->value,
            PlatformIdentifier::Instagram->value,
        ], true)) {
            return $this->markLocalOnly($message, 'No Page Messaging transport for this channel.');
        }

        $connection = $conversation->platformConnection;
        if ($connection === null || ! $connection->allowsOutboundDispatch()) {
            return $this->markActionRequired(
                $message,
                'Page messaging connection is disconnected, expired, or outbound-disabled.'
            );
        }

        if (filled($message->provider_message_id)) {
            return $message;
        }

        if ($message->delivery_status === MessageDeliveryStatus::Submitted) {
            return $this->markActionRequired(
                $message,
                'Previous provider submit was ambiguous. Manual review required before retry.'
            );
        }

        if (in_array($message->delivery_status, [
            MessageDeliveryStatus::Accepted,
            MessageDeliveryStatus::Sent,
            MessageDeliveryStatus::Delivered,
            MessageDeliveryStatus::Read,
            MessageDeliveryStatus::Cancelled,
        ], true)) {
            return $message;
        }

        if ($this->automaticSendBlocked($message, (int) $conversation->business_id)) {
            return $this->markCancelled($message, ChatbotAutomationGate::CANCEL_REASON);
        }

        if (! $this->window->isOpen($conversation)) {
            return $this->markActionRequired(
                $message,
                'Standard messaging window is closed. Free-form Page Messaging send blocked (no invented message tags).'
            );
        }

        $message->delivery_status = MessageDeliveryStatus::Queued;
        $message->delivery_error = null;
        $message->save();

        if ($async) {
            DispatchMetaPageOutboundMessage::dispatch($message->id);
        } else {
            $this->dispatchNow($message->id);
        }

        return $message->refresh();
    }

    public function dispatchNow(int $messageId): Message
    {
        $prepared = $this->prepareSubmit($messageId);

        if ($prepared['skip']) {
            return $prepared['message'];
        }

        return $this->performProviderSend($prepared['snapshot']);
    }

    /**
     * @return array{skip: bool, message: Message, snapshot?: array<string, mixed>}
     */
    private function prepareSubmit(int $messageId): array
    {
        return DB::transaction(function () use ($messageId): array {
            /** @var Message $message */
            $message = Message::query()->whereKey($messageId)->lockForUpdate()->firstOrFail();
            $message->load(['conversation.platformConnection']);

            if (filled($message->provider_message_id)) {
                return ['skip' => true, 'message' => $message];
            }

            if (in_array($message->delivery_status, [
                MessageDeliveryStatus::Cancelled,
                MessageDeliveryStatus::Accepted,
                MessageDeliveryStatus::Sent,
                MessageDeliveryStatus::Delivered,
                MessageDeliveryStatus::Read,
                MessageDeliveryStatus::LocalOnly,
                MessageDeliveryStatus::ActionRequired,
                MessageDeliveryStatus::Failed,
            ], true)) {
                return ['skip' => true, 'message' => $message];
            }

            if ($message->delivery_status === MessageDeliveryStatus::Submitted) {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'Previous provider submit was ambiguous. Manual review required before retry.'
                    ),
                ];
            }

            $conversation = $message->conversation;
            $connection = $conversation?->platformConnection;

            if ($conversation !== null
                && (bool) $message->auto_reply
                && ! $this->entitlements->isEnabled((int) $conversation->business_id, BusinessModule::Chatbot)) {
                return [
                    'skip' => true,
                    'message' => $this->markCancelled(
                        $message,
                        'Automatic reply cancelled — the Chatbot module is disabled for this business.'
                    ),
                ];
            }

            if ($conversation !== null
                && $this->automaticSendBlocked($message, (int) $conversation->business_id)) {
                return [
                    'skip' => true,
                    'message' => $this->markCancelled($message, ChatbotAutomationGate::CANCEL_REASON),
                ];
            }

            if ($this->takenOverByHuman($message)) {
                return [
                    'skip' => true,
                    'message' => $this->markCancelled($message, self::HUMAN_CONTROL_REASON),
                ];
            }

            if ($conversation === null || $connection === null || ! $connection->allowsOutboundDispatch()) {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'Page messaging connection unavailable at dispatch time.'
                    ),
                ];
            }

            if (! $this->window->isOpen($conversation)) {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'Standard messaging window is closed. Free-form Page Messaging send blocked.'
                    ),
                ];
            }

            $recipient = (string) ($conversation->external_id ?: '');
            if (trim($recipient) === '') {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'Conversation is missing a Page-scoped recipient id.'
                    ),
                ];
            }

            $message->delivery_status = MessageDeliveryStatus::Submitted;
            $message->delivery_error = null;
            $message->save();

            return [
                'skip' => false,
                'message' => $message,
                'snapshot' => [
                    'message_id' => $message->id,
                    'connection_id' => $connection->id,
                    'business_id' => (int) $conversation->business_id,
                    'recipient' => $recipient,
                    'body' => (string) $message->content,
                ],
            ];
        });
    }

    /**
     * @param  array{message_id: int, connection_id: int, business_id: int, recipient: string, body: string}  $snapshot
     */
    private function performProviderSend(array $snapshot): Message
    {
        /** @var PlatformConnection $connection */
        $connection = PlatformConnection::query()->whereKey($snapshot['connection_id'])->firstOrFail();
        /** @var Message $message */
        $message = Message::query()->whereKey($snapshot['message_id'])->firstOrFail();

        // Last check before provider HTTP: the chatbot may have been paused, or staff may have
        // taken over, since prepareSubmit. Nothing has reached Meta yet, so a submitted
        // message can safely be cancelled.
        if ($this->automaticSendBlocked($message, $snapshot['business_id'])) {
            return $this->markCancelled($message, ChatbotAutomationGate::CANCEL_REASON);
        }

        if ($this->takenOverByHuman($message)) {
            return $this->markCancelled($message, self::HUMAN_CONTROL_REASON);
        }

        try {
            $result = $this->client->sendText(
                $connection,
                $snapshot['recipient'],
                $snapshot['body'],
            );
        } catch (MetaPageMessagingApiException $e) {
            return $this->markFailed(
                $snapshot['message_id'],
                $e->getMessage(),
                permanent: ($e->httpStatus !== null && $e->httpStatus >= 400 && $e->httpStatus < 500),
            );
        } catch (Throwable $e) {
            Log::warning('meta_page_outbound_unexpected_failure', [
                'message_id' => $snapshot['message_id'],
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            return $this->markActionRequiredById(
                $snapshot['message_id'],
                'Unexpected Page Messaging send failure; manual review required.'
            );
        }

        return DB::transaction(function () use ($snapshot, $result): Message {
            /** @var Message $locked */
            $locked = Message::query()->whereKey($snapshot['message_id'])->lockForUpdate()->firstOrFail();

            if (filled($locked->provider_message_id)) {
                return $locked;
            }

            $locked->provider_message_id = $result['provider_message_id'];
            $locked->provider_accepted_at = now();
            $locked->delivery_status = MessageDeliveryStatus::Accepted;
            $locked->delivery_error = null;
            $locked->metadata = array_merge($locked->metadata ?? [], [
                'page_messaging_recipient_id' => $result['recipient_id'],
                'delivery' => MessageDeliveryStatus::Accepted->value,
            ]);
            $locked->save();

            return $locked->refresh();
        });
    }

    /**
     * Automatic messages need an active chatbot; manual staff replies never do.
     */
    private function automaticSendBlocked(Message $message, int $businessId): bool
    {
        return (bool) $message->auto_reply
            && ! $this->automationGate->allowsAutomaticMessages($businessId);
    }

    /**
     * Automatic messages stop once staff own the conversation. Reads the current status.
     */
    private function takenOverByHuman(Message $message): bool
    {
        return (bool) $message->auto_reply
            && Conversation::query()->find($message->conversation_id)?->allowsAutomaticAiReplies() !== true;
    }

    private function markCancelled(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::Cancelled;
        $message->delivery_error = $reason;
        $message->metadata = array_merge($message->metadata ?? [], [
            'delivery' => MessageDeliveryStatus::Cancelled->value,
            'delivery_note' => $reason,
        ]);
        $message->save();

        return $message->refresh();
    }

    private function markLocalOnly(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::LocalOnly;
        $message->delivery_error = $reason;
        $message->save();

        return $message->refresh();
    }

    private function markActionRequired(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::ActionRequired;
        $message->delivery_error = $reason;
        $message->save();

        return $message->refresh();
    }

    private function markActionRequiredById(int $messageId, string $reason): Message
    {
        /** @var Message $message */
        $message = Message::query()->whereKey($messageId)->firstOrFail();

        return $this->markActionRequired($message, $reason);
    }

    private function markFailed(int $messageId, string $reason, bool $permanent): Message
    {
        return DB::transaction(function () use ($messageId, $reason, $permanent): Message {
            /** @var Message $locked */
            $locked = Message::query()->whereKey($messageId)->lockForUpdate()->firstOrFail();
            $locked->delivery_status = $permanent
                ? MessageDeliveryStatus::Failed
                : MessageDeliveryStatus::ActionRequired;
            $locked->delivery_error = mb_substr($reason, 0, 500);
            $locked->save();

            return $locked->refresh();
        });
    }

    public function cancelQueuedAutoReplies(Conversation $conversation): int
    {
        return Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('auto_reply', true)
            ->where('delivery_status', MessageDeliveryStatus::Queued->value)
            ->whereNull('provider_message_id')
            ->update([
                'delivery_status' => MessageDeliveryStatus::Cancelled->value,
                'delivery_error' => 'Cancelled because the conversation left AI handling before dispatch.',
                'updated_at' => now(),
            ]);
    }

    /**
     * Applies a provider status only to a message owned by the connection's business.
     */
    public function applyProviderStatus(
        PlatformConnection $connection,
        string $providerMessageId,
        string $providerStatus,
    ): ?Message {
        $next = MessageDeliveryStatus::fromProviderStatus($providerStatus);
        if ($next === null) {
            return null;
        }

        return DB::transaction(function () use ($connection, $providerMessageId, $next): ?Message {
            /** @var Message|null $message */
            $message = Message::query()
                ->where('provider_message_id', $providerMessageId)
                ->whereHas('conversation', fn ($query) => $query
                    ->where('business_id', $connection->business_id)
                    ->where('platform_connection_id', $connection->id))
                ->lockForUpdate()
                ->first();

            if ($message === null) {
                return null;
            }

            $current = $message->delivery_status instanceof MessageDeliveryStatus
                ? $message->delivery_status
                : MessageDeliveryStatus::tryFrom((string) $message->delivery_status);

            if ($current !== null && ! $current->canAdvanceTo($next)) {
                return $message;
            }

            $message->delivery_status = $next;

            if ($next === MessageDeliveryStatus::Delivered) {
                $message->delivered_at = $message->delivered_at ?? now();
            }
            if ($next === MessageDeliveryStatus::Read) {
                $message->read_at = $message->read_at ?? now();
                $message->delivered_at = $message->delivered_at ?? now();
            }

            $message->metadata = array_merge($message->metadata ?? [], [
                'delivery' => $next->value,
                'provider_status' => $next->value,
            ]);
            $message->save();

            return $message->refresh();
        });
    }

    public function applyWatermarkStatus(
        PlatformConnection $connection,
        Conversation $conversation,
        int $watermarkMs,
        string $providerStatus,
    ): void {
        if ((int) $conversation->business_id !== (int) $connection->business_id
            || (int) $conversation->platform_connection_id !== (int) $connection->id) {
            return;
        }

        $cutoff = now()->setTimestamp((int) floor($watermarkMs / 1000));

        Message::query()
            ->where('conversation_id', $conversation->id)
            ->whereNotNull('provider_message_id')
            ->whereIn('role', ['assistant', 'human', 'system'])
            ->where(function ($query) use ($cutoff): void {
                $query->where('provider_accepted_at', '<=', $cutoff)
                    ->orWhere(function ($inner) use ($cutoff): void {
                        $inner->whereNull('provider_accepted_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            })
            ->orderBy('id')
            ->each(function (Message $message) use ($connection, $providerStatus): void {
                if (filled($message->provider_message_id)) {
                    $this->applyProviderStatus($connection, (string) $message->provider_message_id, $providerStatus);
                }
            });
    }
}
