<?php

namespace App\Domain\Chatbot\Integrations\WhatsApp;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Jobs\DispatchWhatsAppOutboundMessage;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\ChatbotAutomationGate;
use App\Domain\Chatbot\Services\WhatsAppMessageCostRecorder;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Products\Services\ProductImageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Queues and dispatches WhatsApp outbound messages with explicit delivery states.
 *
 * Persist intent (queued) before HTTP. Mark submitted before the provider call.
 * Provider message id => accepted — not delivered. HTTP is never held inside a DB transaction.
 */
class WhatsAppOutboundDispatcher
{
    public function __construct(
        private readonly WhatsAppCloudApiClient $client,
        private readonly WhatsAppMessagingWindow $window,
        private readonly ModuleEntitlementService $entitlements,
        private readonly ChatbotAutomationGate $automationGate,
        private readonly WhatsAppMessageCostRecorder $messageCosts,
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

        if ($conversation->channel !== PlatformIdentifier::WhatsappBusiness->value) {
            return $this->markLocalOnly($message, 'No WhatsApp transport for this channel.');
        }

        $connection = $conversation->platformConnection;
        if ($connection === null || ! $connection->allowsOutboundDispatch()) {
            return $this->markActionRequired(
                $message,
                'WhatsApp connection is disconnected, expired, or outbound-disabled.'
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

        $message->delivery_status = MessageDeliveryStatus::Queued;
        $message->delivery_error = null;
        $message->save();

        Log::info('whatsapp_outbound_queued', [
            'message_id' => $message->id,
            'conversation_id' => $conversation->id,
            'business_id' => $conversation->business_id,
            'platform_connection_id' => $connection->id,
            'async' => $async,
        ]);

        if ($async) {
            DispatchWhatsAppOutboundMessage::dispatch($message->id);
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

            if ($message->visibility !== MessageVisibility::Customer
                || data_get($message->metadata, 'internal_note')) {
                return ['skip' => true, 'message' => $this->markLocalOnly($message, 'Not eligible for external dispatch.')];
            }

            $conversation = $message->conversation;
            if ($conversation === null || $conversation->isInternalStaffChannel()) {
                return ['skip' => true, 'message' => $this->markLocalOnly($message, 'Internal conversation.')];
            }

            if ((bool) $message->auto_reply
                && ! $this->entitlements->isEnabled((int) $conversation->business_id, BusinessModule::Chatbot)) {
                return [
                    'skip' => true,
                    'message' => $this->markCancelled(
                        $message,
                        'Automatic reply cancelled — the Chatbot module is disabled for this business.'
                    ),
                ];
            }

            if ($this->automaticSendBlocked($message, (int) $conversation->business_id)) {
                return [
                    'skip' => true,
                    'message' => $this->markCancelled($message, ChatbotAutomationGate::CANCEL_REASON),
                ];
            }

            if ((bool) $message->auto_reply
                && ! $conversation->fresh()->allowsAutomaticAiReplies()
                && ! $this->isDeliverableHandoverNotice($message, $conversation->fresh())) {
                return [
                    'skip' => true,
                    'message' => $this->markCancelled(
                        $message,
                        'Automatic reply cancelled — conversation is under human control or resolved.'
                    ),
                ];
            }

            $connection = $conversation->platformConnection;
            if ($connection === null || ! $connection->allowsOutboundDispatch()) {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'WhatsApp connection cannot send (disconnected, unauthorized, or outbound disabled).'
                    ),
                ];
            }

            $recipient = (string) ($conversation->external_id ?: $conversation->customer_phone);
            if (trim($recipient) === '') {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired($message, 'Conversation is missing a WhatsApp recipient id.'),
                ];
            }

            $useTemplate = ! $this->window->isOpen($conversation);
            $templateName = $this->window->configuredFallbackTemplateName();

            if ($useTemplate && $templateName === null) {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'Customer service window is closed and no approved WhatsApp template is configured. Free-form send blocked.'
                    ),
                ];
            }

            $message->delivery_status = MessageDeliveryStatus::Submitted;
            $message->dispatch_attempted_at = now();
            $message->delivery_error = null;
            $message->save();

            $outboundMedia = data_get($message->metadata, 'outbound_media');
            $hasImage = is_array($outboundMedia)
                && ($outboundMedia['kind'] ?? null) === 'image'
                && filled($outboundMedia['path'] ?? null);

            // Free-form image send requires an open customer service window.
            if ($hasImage && $useTemplate) {
                return [
                    'skip' => true,
                    'message' => $this->markActionRequired(
                        $message,
                        'Customer service window is closed; free-form product image send is blocked.'
                    ),
                ];
            }

            return [
                'skip' => false,
                'message' => $message,
                'snapshot' => [
                    'id' => $message->id,
                    'content' => $message->content,
                    'recipient' => $recipient,
                    'use_template' => $useTemplate,
                    'template_name' => $templateName,
                    'template_language' => $this->window->configuredFallbackTemplateLanguage(),
                    'connection_id' => $connection->id,
                    'business_id' => (int) $conversation->business_id,
                    'outbound_media' => $hasImage ? $outboundMedia : null,
                ],
            ];
        });
    }

    /**
     * @param  array{
     *     id: int,
     *     content: string,
     *     recipient: string,
     *     use_template: bool,
     *     template_name: ?string,
     *     template_language: string,
     *     connection_id: int,
     *     business_id: int,
     *     outbound_media?: ?array<string, mixed>
     * }  $snapshot
     */
    private function performProviderSend(array $snapshot): Message
    {
        /** @var PlatformConnection|null $connection */
        $connection = PlatformConnection::query()->whereKey($snapshot['connection_id'])->first();
        /** @var Message $message */
        $message = Message::query()->whereKey($snapshot['id'])->firstOrFail();

        if ($connection === null) {
            return $this->markActionRequired($message, 'Platform connection no longer exists.');
        }

        // Queued jobs must re-check connection status before any provider HTTP call.
        if (! $connection->allowsOutboundDispatch()) {
            return $this->markActionRequired(
                $message,
                'WhatsApp connection cannot send (disconnected, unauthorized, or outbound disabled).'
            );
        }

        // Last check before provider HTTP: the chatbot may have been paused since prepareSubmit.
        // Nothing has reached Meta yet, so a submitted message can safely be cancelled.
        if ($this->automaticSendBlocked($message, $snapshot['business_id'])) {
            return $this->markCancelled($message, ChatbotAutomationGate::CANCEL_REASON);
        }

        try {
            if (is_array($snapshot['outbound_media'] ?? null)) {
                $result = $this->sendOutboundImage($connection, $snapshot, $message);

                if ($result === null) {
                    return $this->markCancelled($message, ChatbotAutomationGate::CANCEL_REASON);
                }
            } elseif ($snapshot['use_template']) {
                $result = $this->client->sendTemplate(
                    $connection,
                    $snapshot['recipient'],
                    (string) $snapshot['template_name'],
                    $snapshot['template_language'],
                );
            } else {
                $result = $this->client->sendText(
                    $connection,
                    $snapshot['recipient'],
                    $snapshot['content'],
                );
            }
        } catch (WhatsAppApiException $e) {
            Log::warning('whatsapp_outbound_failed', [
                'message_id' => $message->id,
                'retryable' => $e->retryable,
                'http_status' => $e->httpStatus,
                'provider_error_code' => $e->providerErrorCode,
                'error' => $this->redact($e->getMessage()),
            ]);

            if ($e->retryable) {
                return $this->markActionRequired(
                    $message,
                    'Provider send failed with a retryable/ambiguous error. Confirm Meta acceptance before resending. '.$this->redact($e->getMessage())
                );
            }

            return $this->markFailed($message, $this->redact($e->getMessage()));
        } catch (Throwable $e) {
            Log::warning('whatsapp_outbound_unexpected', [
                'message_id' => $message->id,
                'error' => $this->redact($e->getMessage()),
            ]);

            return $this->markActionRequired(
                $message,
                'Unexpected send failure. Confirm Meta acceptance before resending.'
            );
        }

        $accepted = DB::transaction(function () use ($message, $result, $snapshot): Message {
            /** @var Message $locked */
            $locked = Message::query()->whereKey($message->id)->lockForUpdate()->firstOrFail();

            if (filled($locked->provider_message_id)) {
                return $locked;
            }

            $locked->provider_message_id = $result['provider_message_id'];
            $locked->delivery_status = MessageDeliveryStatus::Accepted;
            $locked->provider_accepted_at = now();
            $locked->delivery_error = null;
            $locked->metadata = array_merge($locked->metadata ?? [], [
                'whatsapp_send_mode' => $snapshot['use_template'] ? 'template' : 'service_text',
                'delivery' => MessageDeliveryStatus::Accepted->value,
            ]);
            $locked->save();

            return $locked->refresh();
        });

        Log::info('whatsapp_outbound_accepted', [
            'message_id' => $accepted->id,
            'conversation_id' => $accepted->conversation_id,
            'platform_connection_id' => $snapshot['connection_id'],
            'provider_message_id' => $accepted->provider_message_id,
            'send_mode' => is_array($snapshot['outbound_media'] ?? null)
                ? 'service_image'
                : ($snapshot['use_template'] ? 'template' : 'service_text'),
        ]);

        return $accepted;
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
     * Returns null when the chatbot was paused during the upload, before the send.
     *
     * @param  array{
     *     id: int,
     *     content: string,
     *     recipient: string,
     *     business_id: int,
     *     outbound_media?: ?array<string, mixed>
     * }  $snapshot
     * @return array{provider_message_id: string, contacts: array<int, mixed>}|null
     */
    private function sendOutboundImage(PlatformConnection $connection, array $snapshot, Message $message): ?array
    {
        $media = $snapshot['outbound_media'] ?? null;
        if (! is_array($media)) {
            throw new WhatsAppApiException('Outbound image metadata is missing.', retryable: false);
        }

        $path = (string) ($media['path'] ?? '');
        $mime = (string) ($media['mime'] ?? 'image/jpeg');
        $disk = (string) ($media['disk'] ?? ProductImageService::DISK);
        $businessId = (int) ($snapshot['business_id'] ?? $connection->business_id);

        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, $businessId.'/')) {
            throw new WhatsAppApiException('Outbound image path failed tenant validation.', retryable: false);
        }

        if ($disk !== ProductImageService::DISK && $disk !== 'inbound_chat_media') {
            throw new WhatsAppApiException('Outbound image disk is not allowed.', retryable: false);
        }

        if (! Storage::disk($disk)->exists($path)) {
            throw new WhatsAppApiException('Outbound image file is missing.', retryable: false);
        }

        $bytes = Storage::disk($disk)->get($path);
        if (! is_string($bytes) || $bytes === '') {
            throw new WhatsAppApiException('Outbound image file is empty.', retryable: false);
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';
        $uploadedId = $this->client->uploadMedia(
            $connection,
            $bytes,
            $mime,
            'product.'.$extension,
        );

        // The upload can take seconds and shows the customer nothing; re-check before sending.
        if ($this->automaticSendBlocked($message, $snapshot['business_id'])) {
            return null;
        }

        return $this->client->sendImage(
            $connection,
            $snapshot['recipient'],
            $uploadedId,
            (string) ($media['caption'] ?? $snapshot['content'] ?? ''),
        );
    }

    /**
     * A handover notice tells the customer a teammate will follow up. It stays
     * deliverable only while the handover is still unclaimed; once staff take over
     * or resolve the conversation, the automated notice is cancelled like any auto-reply.
     */
    private function isDeliverableHandoverNotice(Message $message, Conversation $conversation): bool
    {
        if ((bool) data_get($message->metadata, 'handover_notice') !== true) {
            return false;
        }

        $status = $conversation->status instanceof ConversationStatus
            ? $conversation->status
            : ConversationStatus::tryFrom((string) $conversation->status);

        return $status === ConversationStatus::NeedsHuman;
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
     *
     * @param  array<string, mixed>|null  $pricing
     */
    public function applyProviderStatus(
        PlatformConnection $connection,
        string $providerMessageId,
        string $providerStatus,
        ?string $errorMessage = null,
        ?array $pricing = null,
    ): ?Message {
        $next = MessageDeliveryStatus::fromProviderStatus($providerStatus);
        if ($next === null) {
            return null;
        }

        $updated = DB::transaction(function () use ($connection, $providerMessageId, $next, $errorMessage): ?Message {
            /** @var Message|null $message */
            $message = Message::query()
                ->where('provider_message_id', $providerMessageId)
                ->whereHas('conversation', fn ($query) => $query->where('business_id', $connection->business_id))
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
            if ($next === MessageDeliveryStatus::Failed) {
                $message->failed_at = now();
                $message->delivery_error = $this->redact($errorMessage ?? 'Provider reported failed delivery.');
            }

            $message->metadata = array_merge($message->metadata ?? [], [
                'delivery' => $next->value,
                'provider_status' => $next->value,
            ]);
            $message->save();

            Log::info('whatsapp_outbound_status_updated', [
                'message_id' => $message->id,
                'provider_message_id' => $providerMessageId,
                'delivery_status' => $next->value,
                'had_error' => $errorMessage !== null,
            ]);

            return $message->refresh();
        });

        if ($updated !== null) {
            $this->messageCosts->recordFromStatus($connection, $updated, $providerStatus, $pricing);
        }

        return $updated;
    }

    private function markLocalOnly(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::LocalOnly;
        $message->delivery_error = $reason;
        $message->metadata = array_merge($message->metadata ?? [], [
            'delivery' => MessageDeliveryStatus::LocalOnly->value,
            'delivery_note' => $reason,
        ]);
        $message->save();

        return $message->refresh();
    }

    private function markActionRequired(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::ActionRequired;
        $message->failed_at = now();
        $message->delivery_error = $reason;
        $message->metadata = array_merge($message->metadata ?? [], [
            'delivery' => MessageDeliveryStatus::ActionRequired->value,
            'delivery_note' => $reason,
        ]);
        $message->save();

        return $message->refresh();
    }

    private function markFailed(Message $message, string $reason): Message
    {
        $message->delivery_status = MessageDeliveryStatus::Failed;
        $message->failed_at = now();
        $message->delivery_error = $reason;
        $message->metadata = array_merge($message->metadata ?? [], [
            'delivery' => MessageDeliveryStatus::Failed->value,
            'delivery_note' => $reason,
        ]);
        $message->save();

        return $message->refresh();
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

    private function redact(string $message): string
    {
        $message = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 400);
    }
}
