<?php

namespace App\Domain\Chatbot\Integrations\Meta\PageMessaging;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookAccountSplitter;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\ChatbotAutomationGate;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Domain\Conversations\Services\MissedWhilePausedAttention;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes Messenger / Instagram Page Messaging inbound text after durable accept.
 *
 * Payload shape uses entry[].messaging[] (not WhatsApp changes[].value.messages).
 * Reuses ConversationManager + sales/proposal pipeline; outbound via Page Send API.
 */
class MetaPageMessagingInboundProcessor
{
    public function __construct(
        private readonly PlatformConversationResolver $conversations,
        private readonly ConversationManager $conversationManager,
        private readonly MetaPageMessagingOutboundDispatcher $outbound,
        private readonly HumanHandoverService $handover,
        private readonly ModuleEntitlementService $entitlements,
        private readonly ChatbotAutomationGate $automationGate,
        private readonly MissedWhilePausedAttention $missedWhilePaused,
        private readonly ConversationAttributionService $attributions,
    ) {}

    public function processInboundMessages(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        bool $recoveryFinalAttempt = false,
    ): void {
        $payload = is_array($event->payload) ? $event->payload : [];

        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $messaging = $entry['messaging'] ?? [];
            if (! is_array($messaging) || $messaging === []) {
                continue;
            }

            if (! $this->entryBelongsToConnection($entry, $connection)) {
                continue;
            }

            foreach ($messaging as $item) {
                if (! is_array($item)) {
                    continue;
                }

                if ($this->handleStatusEvent($item, $connection)) {
                    continue;
                }

                if (data_get($item, 'message.is_echo') === true) {
                    $this->handlePageEcho($event, $connection, $item);

                    continue;
                }

                $senderId = (string) data_get($item, 'sender.id', '');
                if ($senderId === '') {
                    continue;
                }

                $referral = $this->extractPageReferral($item);
                $message = $item['message'] ?? null;
                if (! is_array($message)) {
                    if ($referral !== null) {
                        $conversation = $this->conversations->findOrCreateForInbound(
                            $connection,
                            externalThreadId: $senderId,
                            customerName: null,
                            customerPhone: null,
                        );

                        if (! $conversation->isInternalStaffChannel()) {
                            $this->attributions->capturePageReferral($conversation, $referral);
                        }
                    }

                    continue;
                }

                $providerMessageId = isset($message['mid']) ? (string) $message['mid'] : null;
                $text = isset($message['text']) ? trim((string) $message['text']) : '';
                $hasAttachments = isset($message['attachments']) && is_array($message['attachments']) && $message['attachments'] !== [];
                $isText = $text !== '' && ! $hasAttachments;

                if ($providerMessageId !== null
                    && $this->messageIdBelongsToAnotherBusiness($providerMessageId, (int) $connection->business_id)) {
                    Log::warning('meta_page_inbound_message_id_tenant_conflict', [
                        'webhook_event_id' => $event->id,
                        'business_id' => $connection->business_id,
                        'platform_connection_id' => $connection->id,
                        'provider_message_id' => $providerMessageId,
                    ]);

                    continue;
                }

                $conversation = $this->conversations->findOrCreateForInbound(
                    $connection,
                    externalThreadId: $senderId,
                    customerName: null,
                    customerPhone: null,
                );

                if ($conversation->isInternalStaffChannel()) {
                    continue;
                }

                if ($referral !== null) {
                    $this->attributions->capturePageReferral($conversation, $referral);
                } else {
                    $this->attributions->attachLeadsIfPresent($conversation);
                }

                if ($providerMessageId !== null) {
                    $existingInbound = $this->findPersistedInbound($providerMessageId, (int) $connection->business_id);

                    if ($existingInbound !== null) {
                        if (! $isText) {
                            continue;
                        }

                        if ($this->inboundAiProcessingComplete($existingInbound)) {
                            $this->ensureOutboundForCompletedInbound($existingInbound, $connection);

                            continue;
                        }

                        $this->handleTextInbound(
                            $event,
                            $connection,
                            $conversation->fresh(),
                            $text,
                            $providerMessageId,
                            recoveryFinalAttempt: $recoveryFinalAttempt,
                            recovering: true,
                        );

                        continue;
                    }
                }

                if ($isText) {
                    $this->handleTextInbound(
                        $event,
                        $connection,
                        $conversation,
                        $text,
                        $providerMessageId,
                        recoveryFinalAttempt: $recoveryFinalAttempt,
                        recovering: false,
                    );

                    continue;
                }

                if ($hasAttachments) {
                    $this->handleAttachmentInbound(
                        $event,
                        $connection,
                        $conversation,
                        $providerMessageId,
                    );

                    continue;
                }

                $this->persistUnsupportedInbound(
                    $conversation,
                    $event,
                    $providerMessageId,
                    'unsupported',
                );
            }
        }
    }

    private function handleTextInbound(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        Conversation $conversation,
        string $text,
        ?string $providerMessageId,
        bool $recoveryFinalAttempt = false,
        bool $recovering = false,
    ): void {
        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        $chatbotModuleEnabled = $this->entitlements->isEnabled((int) $connection->business_id, BusinessModule::Chatbot);
        $chatbotActive = $this->automationGate->allowsAutomaticMessages((int) $connection->business_id);
        $canAutoReply = $chatbotModuleEnabled
            && $chatbotActive
            && $conversation->allowsAutomaticAiReplies()
            && $connection->allowsOutboundDispatch();

        if (! $canAutoReply) {
            $this->persistCustomerMessage(
                $conversation,
                $text,
                $providerMessageId,
                $event->id,
                extraMeta: [
                    'ai_suppressed' => true,
                    'chatbot_module_disabled' => ! $chatbotModuleEnabled,
                    'chatbot_not_active' => ! $chatbotActive,
                    'conversation_status' => $conversation->status?->value,
                    'outbound_enabled' => $connection->allowsOutboundDispatch(),
                    'ai_processing_complete' => true,
                ],
            );
            $this->missedWhilePaused->markIfChatbotInactive($conversation);

            return;
        }

        try {
            $assistant = $this->conversationManager->handleCustomerMessage(
                $conversation->fresh(),
                $text,
                source: 'meta_page_webhook',
                inboundMeta: [
                    'provider_message_id' => $providerMessageId,
                    'webhook_event_id' => $event->id,
                    'ai_recovery_final_attempt' => $recoveryFinalAttempt,
                    'ai_recovering' => $recovering,
                ],
            );
        } catch (Throwable $e) {
            $this->ensureProviderMessageIdLinked($conversation, $providerMessageId);

            $outcome = $this->resolveOutcome($e);
            $retryable = $this->isRetryableFailure($e) && ! $recoveryFinalAttempt;

            if ($retryable) {
                throw new WhatsAppInboundAiRetryableException(
                    message: 'Transient Page Messaging inbound AI failure; queue will retry.',
                    outcome: $outcome,
                    conversationId: (int) $conversation->id,
                    webhookEventId: (int) $event->id,
                    providerMessageId: $providerMessageId,
                    previous: $e,
                );
            }

            if ($conversation->fresh()->allowsAutomaticAiReplies()) {
                $this->handover->requestHandover(
                    $conversation->fresh(),
                    HandoverReason::ProviderFailure,
                    note: 'Page Messaging inbound AI exhausted retries or permanent provider failure.',
                );
            }

            return;
        }

        $this->ensureProviderMessageIdLinked($conversation, $providerMessageId);

        $this->dispatchCustomerVisibleReply($assistant, $conversation);
    }

    private function ensureOutboundForCompletedInbound(Message $inbound, PlatformConnection $connection): void
    {
        if ($inbound->role !== 'customer') {
            return;
        }

        $assistant = $this->findSuccessfulAssistantReply($inbound)
            ?? $this->findCustomerVisibleNotice($inbound);
        if ($assistant === null || ! $connection->allowsOutboundDispatch()) {
            return;
        }

        $this->dispatchCustomerVisibleReply($assistant, $inbound->conversation ?? $assistant->conversation);
    }

    private function dispatchCustomerVisibleReply(Message $message, ?Conversation $conversation): void
    {
        if ($conversation === null) {
            return;
        }

        $customerVisible = $message->visibility === MessageVisibility::Customer
            && in_array($message->role, ['assistant', 'system'], true);

        if (! $customerVisible) {
            return;
        }

        // Assistant replies are automatic and must stop after pause or takeover.
        // Handover / credit-block notices are sent because the conversation already
        // left AI handling, so they must not be cancelled as auto-replies.
        $shouldAutoReply = $message->role === 'assistant';
        if ((bool) $message->auto_reply !== $shouldAutoReply) {
            $message->auto_reply = $shouldAutoReply;
            $message->save();
        }

        $dispatched = $this->outbound->queueIfApplicable($message->fresh());
        if (! $dispatched->delivery_status?->isTerminalFailure()) {
            $this->missedWhilePaused->clear($conversation);
        }
    }

    private function findCustomerVisibleNotice(Message $customerMessage): ?Message
    {
        return Message::query()
            ->where('conversation_id', $customerMessage->conversation_id)
            ->where('role', 'system')
            ->where('visibility', MessageVisibility::Customer->value)
            ->where('metadata->in_reply_to_message_id', $customerMessage->id)
            ->orderBy('id')
            ->first();
    }

    private function inboundAiProcessingComplete(Message $inbound): bool
    {
        if ((bool) data_get($inbound->metadata, 'ai_suppressed') === true) {
            return true;
        }

        if ((bool) data_get($inbound->metadata, 'ai_processing_complete') === true) {
            return true;
        }

        if ($this->findSuccessfulAssistantReply($inbound) !== null) {
            return true;
        }

        return Message::query()
            ->where('conversation_id', $inbound->conversation_id)
            ->where('role', 'system')
            ->where('metadata->in_reply_to_message_id', $inbound->id)
            ->where('metadata->ai_suppressed', true)
            ->exists();
    }

    private function findSuccessfulAssistantReply(Message $customerMessage): ?Message
    {
        return Message::query()
            ->where('conversation_id', $customerMessage->conversation_id)
            ->where('role', 'assistant')
            ->where('visibility', MessageVisibility::Customer->value)
            ->where('metadata->in_reply_to_message_id', $customerMessage->id)
            ->where(function ($query): void {
                $query->where('metadata->outcome', 'success')
                    ->orWhere('metadata->outcome', 'approved_faq');
            })
            ->orderBy('id')
            ->first();
    }

    private function findPersistedInbound(string $providerMessageId, int $businessId): ?Message
    {
        return Message::query()
            ->where('provider_message_id', $providerMessageId)
            ->whereHas('conversation', fn ($query) => $query->where('business_id', $businessId))
            ->orderBy('id')
            ->first();
    }

    /**
     * Provider message ids are unique across tenants, so an id already stored for
     * another business cannot be saved here. Only existence is checked; the other
     * tenant's message is never read or changed.
     */
    private function messageIdBelongsToAnotherBusiness(string $providerMessageId, int $businessId): bool
    {
        return Message::query()
            ->where('provider_message_id', $providerMessageId)
            ->whereHas('conversation', fn ($query) => $query->where('business_id', '!=', $businessId))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function extractPageReferral(array $item): ?array
    {
        foreach ([
            data_get($item, 'message.referral'),
            data_get($item, 'postback.referral'),
            $item['referral'] ?? null,
        ] as $referral) {
            if (is_array($referral) && $referral !== []) {
                return $referral;
            }
        }

        return null;
    }

    /**
     * Last line of defence: never handle another account's entry under this tenant.
     *
     * @param  array<string, mixed>  $entry
     */
    private function entryBelongsToConnection(array $entry, PlatformConnection $connection): bool
    {
        $accountId = MetaWebhookAccountSplitter::entryAccountId($entry);
        if ($accountId !== null && $accountId === (string) $connection->external_account_id) {
            return true;
        }

        Log::warning('meta_page_webhook_entry_account_mismatch', [
            'platform_connection_id' => $connection->id,
            'external_account_id' => $accountId,
        ]);

        return false;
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
        // An AI retry reaches this after the message was already saved (e.g. paused in between).
        $existing = $providerMessageId !== null
            ? $this->findPersistedInbound($providerMessageId, (int) $conversation->business_id)
            : null;
        if ($existing !== null) {
            $existing->metadata = array_merge($existing->metadata ?? [], $extraMeta);
            $existing->save();

            return $existing;
        }

        try {
            return $conversation->messages()->create([
                'role' => 'customer',
                'visibility' => MessageVisibility::Customer,
                'content' => $text,
                'provider_message_id' => $providerMessageId,
                'metadata' => array_merge([
                    'source' => 'meta_page_webhook',
                    'webhook_event_id' => $webhookEventId,
                ], $extraMeta),
            ]);
        } catch (QueryException $e) {
            if ($providerMessageId !== null) {
                $existing = $this->findPersistedInbound($providerMessageId, (int) $conversation->business_id);
                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function handleStatusEvent(array $item, PlatformConnection $connection): bool
    {
        $deliveryMids = data_get($item, 'delivery.mids');
        $deliveryWatermark = data_get($item, 'delivery.watermark');
        $readMid = data_get($item, 'read.mid');
        $readWatermark = data_get($item, 'read.watermark');

        if (! is_array($deliveryMids) && $deliveryWatermark === null && $readMid === null && $readWatermark === null) {
            return false;
        }

        if (is_array($deliveryMids)) {
            foreach ($deliveryMids as $mid) {
                if (is_string($mid) && $mid !== '') {
                    $this->outbound->applyProviderStatus($connection, $mid, 'delivered');
                }
            }
        }

        if (is_string($readMid) && $readMid !== '') {
            $this->outbound->applyProviderStatus($connection, $readMid, 'read');
        }

        $customerId = (string) data_get($item, 'sender.id', '');
        $conversation = $customerId !== ''
            ? $this->findConversationForStatus($connection, $customerId)
            : null;

        if ($conversation !== null && is_numeric($deliveryWatermark)) {
            $this->outbound->applyWatermarkStatus($connection, $conversation, (int) $deliveryWatermark, 'delivered');
        }

        if ($conversation !== null && is_numeric($readWatermark)) {
            $this->outbound->applyWatermarkStatus($connection, $conversation, (int) $readWatermark, 'read');
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function handlePageEcho(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        array $item,
    ): void {
        $message = $item['message'] ?? null;
        if (! is_array($message)) {
            return;
        }

        $providerMessageId = isset($message['mid']) ? (string) $message['mid'] : null;
        $customerId = (string) data_get($item, 'recipient.id', '');
        if ($customerId === '') {
            return;
        }

        if ($providerMessageId !== null
            && $this->messageIdBelongsToAnotherBusiness($providerMessageId, (int) $connection->business_id)) {
            Log::warning('meta_page_echo_message_id_tenant_conflict', [
                'webhook_event_id' => $event->id,
                'business_id' => $connection->business_id,
                'platform_connection_id' => $connection->id,
                'provider_message_id' => $providerMessageId,
            ]);

            return;
        }

        if ($providerMessageId !== null
            && $this->findPersistedInbound($providerMessageId, (int) $connection->business_id) !== null) {
            return;
        }

        if ($providerMessageId !== null && $this->echoMatchesOwnOutbound($providerMessageId, $connection)) {
            return;
        }

        $conversation = $this->conversations->findOrCreateForInbound(
            $connection,
            externalThreadId: $customerId,
        );

        if ($conversation->isInternalStaffChannel()) {
            return;
        }

        $text = isset($message['text']) ? trim((string) $message['text']) : '';
        if ($text === '') {
            $text = '[Staff replied from the Page or Instagram inbox]';
        }

        try {
            $conversation->messages()->create([
                'role' => 'human',
                'visibility' => MessageVisibility::Customer,
                'content' => $text,
                'provider_message_id' => $providerMessageId,
                'auto_reply' => false,
                'metadata' => [
                    'source' => 'meta_page_echo',
                    'webhook_event_id' => $event->id,
                    'native_inbox_reply' => true,
                ],
            ]);
        } catch (QueryException) {
            return;
        }

        if ($conversation->fresh()->status?->value !== 'resolved') {
            $this->handover->requestHandover(
                $conversation->fresh(),
                HandoverReason::StaffTakeover,
                note: 'Staff replied from the Facebook Page or Instagram inbox.',
            );
        }
    }

    private function handleAttachmentInbound(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        Conversation $conversation,
        ?string $providerMessageId,
    ): void {
        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        $customer = $this->persistCustomerMessage(
            $conversation,
            '[Customer sent an attachment]',
            $providerMessageId,
            $event->id,
            extraMeta: [
                'unsupported_inbound_type' => 'attachment',
                'ai_processing_complete' => true,
            ],
        );

        $chatbotActive = $this->automationGate->allowsAutomaticMessages((int) $connection->business_id)
            && $this->entitlements->isEnabled((int) $connection->business_id, BusinessModule::Chatbot);

        if (! $chatbotActive) {
            $this->missedWhilePaused->markIfChatbotInactive($conversation);

            return;
        }

        if ($conversation->fresh()->allowsAutomaticAiReplies()) {
            $this->handover->requestHandover(
                $conversation->fresh(),
                HandoverReason::AiUncertain,
                note: 'Customer sent a Messenger or Instagram attachment that needs staff review.',
            );
        }

        $notice = $conversation->messages()->create([
            'role' => 'system',
            'visibility' => MessageVisibility::Customer,
            'content' => 'A human teammate will continue this conversation. Automated AI replies are paused.',
            'auto_reply' => false,
            'metadata' => [
                'ai_suppressed' => true,
                'in_reply_to_message_id' => $customer->id,
                'conversation_status' => $conversation->fresh()->status?->value,
            ],
        ]);

        $this->dispatchCustomerVisibleReply($notice, $conversation->fresh());
    }

    private function echoMatchesOwnOutbound(string $providerMessageId, PlatformConnection $connection): bool
    {
        return Message::query()
            ->where('provider_message_id', $providerMessageId)
            ->whereIn('role', ['assistant', 'human', 'system'])
            ->whereHas('conversation', fn ($query) => $query
                ->where('business_id', $connection->business_id)
                ->where('platform_connection_id', $connection->id))
            ->exists();
    }

    private function findConversationForStatus(PlatformConnection $connection, string $customerId): ?Conversation
    {
        return Conversation::query()
            ->where('business_id', $connection->business_id)
            ->where('platform_connection_id', $connection->id)
            ->where('channel', $connection->platform->value)
            ->where('external_id', $customerId)
            ->first();
    }

    private function persistUnsupportedInbound(
        Conversation $conversation,
        PlatformWebhookEvent $event,
        ?string $providerMessageId,
        string $type,
    ): void {
        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        try {
            $conversation->messages()->create([
                'role' => 'system',
                'visibility' => MessageVisibility::Internal,
                'content' => 'Unsupported inbound Page Messaging type: '.$type,
                'provider_message_id' => $providerMessageId,
                'metadata' => [
                    'source' => 'meta_page_webhook',
                    'webhook_event_id' => $event->id,
                    'unsupported_inbound_type' => $type,
                    'ai_processing_complete' => true,
                    'pending_media_transcription' => true,
                ],
            ]);
        } catch (QueryException) {
            // Duplicate provider id — already recorded.
        }

        $this->missedWhilePaused->markIfChatbotInactive($conversation);
    }

    private function ensureProviderMessageIdLinked(Conversation $conversation, ?string $providerMessageId): void
    {
        if ($providerMessageId === null || $providerMessageId === '') {
            return;
        }

        $customer = $conversation->messages()
            ->where('role', 'customer')
            ->where(function ($query) use ($providerMessageId) {
                $query->where('provider_message_id', $providerMessageId)
                    ->orWhere('metadata->provider_message_id', $providerMessageId);
            })
            ->orderByDesc('id')
            ->first();

        if ($customer !== null && blank($customer->provider_message_id)) {
            $customer->provider_message_id = $providerMessageId;
            $customer->save();
        }
    }

    private function resolveOutcome(Throwable $e): AiRequestOutcome
    {
        if ($e instanceof AiGatewayException) {
            return $e->outcome;
        }

        return AiRequestOutcome::Unknown;
    }

    private function isRetryableFailure(Throwable $e): bool
    {
        if ($e instanceof AiGatewayException) {
            return $e->retryable;
        }

        return false;
    }
}
