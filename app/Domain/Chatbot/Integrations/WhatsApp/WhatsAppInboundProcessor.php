<?php

namespace App\Domain\Chatbot\Integrations\WhatsApp;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Billing\Services\AiUsageEligibilityService;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookAccountSplitter;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\ChatbotAutomationGate;
use App\Domain\Chatbot\Services\ProductImageOutboundService;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Domain\Conversations\Services\MissedWhilePausedAttention;
use App\Domain\Media\Exceptions\MediaException;
use App\Domain\Media\Services\InboundMediaMessageService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes WhatsApp inbound messages and status notifications after durable accept.
 *
 * Inbound wamid persistence is idempotent and separate from AI-processing completion.
 * Transient AI failures after inbound persistence can be recovered on job/webhook retry
 * without duplicating the customer message or regenerating a completed assistant reply.
 */
class WhatsAppInboundProcessor
{
    public function __construct(
        private readonly PlatformConversationResolver $conversations,
        private readonly ConversationManager $conversationManager,
        private readonly WhatsAppOutboundDispatcher $outbound,
        private readonly HumanHandoverService $handover,
        private readonly InboundMediaMessageService $inboundMedia,
        private readonly ProductImageOutboundService $productImageOutbound,
        private readonly ConversationAttributionService $attributions,
        private readonly ModuleEntitlementService $entitlements,
        private readonly ChatbotAutomationGate $automationGate,
        private readonly AiUsageEligibilityService $aiUsageEligibility,
        private readonly MissedWhilePausedAttention $missedWhilePaused,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function processStatusesOnly(PlatformConnection $connection, array $payload): void
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change) || ! $this->changeBelongsToConnection($change, $connection)) {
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

                    $pricing = $status['pricing'] ?? null;

                    $this->outbound->applyProviderStatus(
                        $connection,
                        (string) $status['id'],
                        (string) $status['status'],
                        $errorMessage,
                        is_array($pricing) ? $pricing : null,
                    );
                }
            }
        }
    }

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

            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change) || ! $this->changeBelongsToConnection($change, $connection)) {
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

                    Log::info('whatsapp_inbound_message_parsed', [
                        'webhook_event_id' => $event->id,
                        'business_id' => $connection->business_id,
                        'platform_connection_id' => $connection->id,
                        'phone_number_id' => $connection->external_account_id,
                        'provider_message_id' => $providerMessageId,
                        'message_type' => $type,
                        'from_present' => $from !== '',
                    ]);

                    if ($providerMessageId !== null
                        && $this->messageIdBelongsToAnotherBusiness($providerMessageId, (int) $connection->business_id)) {
                        Log::warning('whatsapp_inbound_message_id_tenant_conflict', [
                            'webhook_event_id' => $event->id,
                            'business_id' => $connection->business_id,
                            'platform_connection_id' => $connection->id,
                            'provider_message_id' => $providerMessageId,
                        ]);

                        continue;
                    }

                    $conversation = $this->conversations->findOrCreateForInbound(
                        $connection,
                        externalThreadId: $from,
                        customerName: $contactName !== '' ? $contactName : null,
                        customerPhone: $from,
                    );

                    if ($conversation->isInternalStaffChannel()) {
                        continue;
                    }

                    $referral = $message['referral'] ?? null;
                    if (is_array($referral)) {
                        $this->attributions->captureWhatsAppReferral($conversation, $referral);
                    } else {
                        $this->attributions->attachLeadsIfPresent($conversation);
                    }

                    $text = data_get($message, 'text.body');
                    $isText = $type === 'text' && is_string($text) && trim($text) !== '';

                    if ($providerMessageId !== null) {
                        $existingInbound = $this->findPersistedInbound($providerMessageId, (int) $connection->business_id);

                        if ($existingInbound !== null) {
                            Log::info('whatsapp_inbound_duplicate_provider_message', [
                                'webhook_event_id' => $event->id,
                                'business_id' => $connection->business_id,
                                'platform_connection_id' => $connection->id,
                                'provider_message_id' => $providerMessageId,
                                'customer_message_id' => $existingInbound->id,
                                'message_type' => $type,
                                'ai_complete' => $this->inboundAiProcessingComplete($existingInbound),
                            ]);

                            if ($this->inboundAiProcessingComplete($existingInbound)) {
                                $this->ensureOutboundForCompletedInbound($existingInbound, $connection);

                                continue;
                            }

                            // Text and media-converted turns: resume ConversationManager using
                            // persisted customer content (avoids re-transcription / re-vision).
                            $this->logRecoveryAttempt($event, $conversation, $providerMessageId, $existingInbound, $recoveryFinalAttempt);

                            $recoveryContent = trim((string) $existingInbound->content);
                            if ($recoveryContent === '' && $isText) {
                                $recoveryContent = trim((string) $text);
                            }

                            if ($recoveryContent === '') {
                                continue;
                            }

                            $this->handleTextInbound(
                                $event,
                                $connection,
                                $conversation->fresh(),
                                $recoveryContent,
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
                            trim((string) $text),
                            $providerMessageId,
                            recoveryFinalAttempt: $recoveryFinalAttempt,
                            recovering: false,
                        );

                        continue;
                    }

                    if ($type === 'image') {
                        $mediaId = (string) data_get($message, 'image.id', '');
                        $caption = data_get($message, 'image.caption');
                        if ($mediaId !== '') {
                            $this->handleMediaInbound(
                                $event,
                                $connection,
                                $conversation,
                                kind: 'image',
                                providerMediaId: $mediaId,
                                providerMessageId: $providerMessageId,
                                caption: is_string($caption) ? $caption : null,
                                recoveryFinalAttempt: $recoveryFinalAttempt,
                            );

                            continue;
                        }
                    }

                    if ($type === 'audio' || $type === 'voice') {
                        $mediaId = (string) (data_get($message, 'audio.id') ?: data_get($message, 'voice.id') ?: '');
                        if ($mediaId !== '') {
                            $this->handleMediaInbound(
                                $event,
                                $connection,
                                $conversation,
                                kind: 'audio',
                                providerMediaId: $mediaId,
                                providerMessageId: $providerMessageId,
                                recoveryFinalAttempt: $recoveryFinalAttempt,
                            );

                            continue;
                        }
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

    /**
     * @param  array<string, mixed>  $extraInboundMeta
     */
    private function handleTextInbound(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        Conversation $conversation,
        string $text,
        ?string $providerMessageId,
        bool $recoveryFinalAttempt = false,
        bool $recovering = false,
        array $extraInboundMeta = [],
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
                extraMeta: array_merge($extraInboundMeta, [
                    'ai_suppressed' => true,
                    'chatbot_module_disabled' => ! $chatbotModuleEnabled,
                    'chatbot_not_active' => ! $chatbotActive,
                    'conversation_status' => $conversation->status?->value,
                    'outbound_enabled' => $connection->allowsOutboundDispatch(),
                    'ai_processing_complete' => true,
                ]),
            );
            $this->missedWhilePaused->markIfChatbotInactive($conversation);

            Log::info('whatsapp_inbound_ai_suppressed', [
                'conversation_id' => $conversation->id,
                'webhook_event_id' => $event->id,
                'provider_message_id' => $providerMessageId,
                'recovering' => $recovering,
                'conversation_status' => $conversation->status?->value,
                'outbound_enabled' => $connection->allowsOutboundDispatch(),
                'chatbot_module_enabled' => $chatbotModuleEnabled,
                'chatbot_active' => $chatbotActive,
            ]);

            return;
        }

        Log::info('whatsapp_inbound_ai_started', [
            'conversation_id' => $conversation->id,
            'business_id' => $connection->business_id,
            'platform_connection_id' => $connection->id,
            'webhook_event_id' => $event->id,
            'provider_message_id' => $providerMessageId,
            'recovering' => $recovering,
            'recovery_final_attempt' => $recoveryFinalAttempt,
        ]);

        try {
            $assistant = $this->conversationManager->handleCustomerMessage(
                $conversation->fresh(),
                $text,
                source: 'whatsapp_webhook',
                inboundMeta: array_merge([
                    'provider_message_id' => $providerMessageId,
                    'webhook_event_id' => $event->id,
                    'ai_recovery_final_attempt' => $recoveryFinalAttempt,
                    'ai_recovering' => $recovering,
                ], $extraInboundMeta),
            );
        } catch (Throwable $e) {
            $this->ensureProviderMessageIdLinked($conversation, $providerMessageId);

            $outcome = $this->resolveOutcome($e);
            $retryable = $this->isRetryableFailure($e) && ! $recoveryFinalAttempt;

            Log::warning($retryable ? 'whatsapp_inbound_ai_retryable_failure' : 'whatsapp_inbound_ai_terminal_failure', [
                'conversation_id' => $conversation->id,
                'webhook_event_id' => $event->id,
                'provider_message_id' => $providerMessageId,
                'outcome' => $outcome->value,
                'retryable' => $retryable,
                'recovery_final_attempt' => $recoveryFinalAttempt,
                'recovering' => $recovering,
                'error_class' => class_basename($e),
                'error' => mb_substr($this->redact($e->getMessage()), 0, 200),
            ]);

            if ($retryable) {
                throw new WhatsAppInboundAiRetryableException(
                    message: 'Transient WhatsApp inbound AI failure; queue will retry.',
                    outcome: $outcome,
                    conversationId: (int) $conversation->id,
                    webhookEventId: (int) $event->id,
                    providerMessageId: $providerMessageId,
                    previous: $e,
                );
            }

            // Terminal: ensure human attention without leaving the job retrying forever.
            if ($conversation->fresh()->allowsAutomaticAiReplies()) {
                $this->handover->requestHandover(
                    $conversation->fresh(),
                    HandoverReason::ProviderFailure,
                    note: 'WhatsApp inbound AI exhausted retries or permanent provider failure.',
                );
            }

            return;
        }

        // Ensure inbound provider id on the customer message.
        $this->ensureProviderMessageIdLinked($conversation, $providerMessageId);

        Log::info('whatsapp_inbound_ai_completed', [
            'conversation_id' => $conversation->id,
            'business_id' => $connection->business_id,
            'platform_connection_id' => $connection->id,
            'webhook_event_id' => $event->id,
            'provider_message_id' => $providerMessageId,
            'assistant_message_id' => $assistant->id,
            'assistant_role' => $assistant->role,
            'outcome' => data_get($assistant->metadata, 'outcome'),
            'recovering' => $recovering,
        ]);

        if ($assistant->role === 'assistant'
            && $assistant->visibility === MessageVisibility::Customer) {
            $assistant->auto_reply = true;
            $assistant->save();

            // Image-vision turns use synthetic text that contains "photo" and may name
            // catalog products — that must not be treated as a customer photo request.
            $skipPhoto = $this->shouldSkipProductImageOutboundForMediaTurn(
                $providerMessageId,
                (int) $connection->business_id,
                $extraInboundMeta,
            );
            $extraPhotoMessage = null;
            if (! $skipPhoto) {
                $extraPhotoMessage = $this->productImageOutbound->attachToAssistantReply(
                    $connection,
                    $conversation->fresh(),
                    trim((string) $text),
                    $assistant->fresh(),
                );
            }

            $dispatched = $this->outbound->queueIfApplicable($assistant->fresh());
            $this->clearMissedMarkerIfAnswered($conversation, $dispatched);

            if ($extraPhotoMessage !== null) {
                $this->outbound->queueIfApplicable($extraPhotoMessage->fresh());
            }

            if (! $skipPhoto) {
                $this->productImageOutbound->handoverIfUnmatchedPhotoRequest(
                    $connection,
                    $conversation->fresh(),
                    trim((string) $text),
                );
            }
        }
    }

    /**
     * Skip product-image request detection for inbound image-vision customer turns.
     * Ordinary text (and audio transcription) photo requests remain eligible.
     *
     * @param  array<string, mixed>  $extraInboundMeta
     */
    private function shouldSkipProductImageOutboundForMediaTurn(
        ?string $providerMessageId,
        int $businessId,
        array $extraInboundMeta,
    ): bool {
        if ((bool) ($extraInboundMeta['from_image_vision'] ?? false) === true) {
            return true;
        }

        if ($providerMessageId === null || $providerMessageId === '') {
            return false;
        }

        $inbound = $this->findPersistedInbound($providerMessageId, $businessId);

        return $inbound !== null
            && (bool) data_get($inbound->metadata, 'from_image_vision') === true;
    }

    private function handleMediaInbound(
        PlatformWebhookEvent $event,
        PlatformConnection $connection,
        Conversation $conversation,
        string $kind,
        string $providerMediaId,
        ?string $providerMessageId,
        ?string $caption = null,
        bool $recoveryFinalAttempt = false,
    ): void {
        if ($providerMessageId !== null) {
            $existing = $this->findPersistedInbound($providerMessageId, (int) $connection->business_id);
            if ($existing !== null) {
                if ($this->inboundAiProcessingComplete($existing)) {
                    return;
                }

                // Incomplete AI after media already became customer text: resume without re-analysis.
                if ($this->mediaTurnAlreadyAnalyzed($existing)) {
                    $this->handleTextInbound(
                        $event,
                        $connection,
                        $conversation->fresh(),
                        trim((string) $existing->content),
                        $providerMessageId,
                        recoveryFinalAttempt: $recoveryFinalAttempt,
                        recovering: true,
                    );

                    return;
                }
            }
        }

        $business = Business::query()->find($connection->business_id);
        if ($business === null) {
            $this->persistUnsupportedInbound($conversation, $event, $providerMessageId, $kind);

            return;
        }

        $conversation->forceFill([
            'last_customer_inbound_at' => now(),
            'last_message_at' => now(),
        ])->save();

        // Chatbot off or paused, subscription expired or credits used up: keep the inbound record (and
        // provider media id for staff follow-up) but skip download, vision/transcription
        // and any reply.
        $chatbotModuleEnabled = $this->entitlements->isEnabled($business, BusinessModule::Chatbot);
        $chatbotActive = $this->automationGate->allowsAutomaticMessages((int) $business->id);
        $eligibility = $chatbotModuleEnabled && $chatbotActive
            ? $this->aiUsageEligibility->evaluate($business)
            : null;
        $billingBlockCode = $eligibility !== null && ! $eligibility['eligible'] ? $eligibility['code'] : null;

        if (! $chatbotModuleEnabled || ! $chatbotActive || $billingBlockCode !== null) {
            if ($billingBlockCode !== null) {
                $this->aiUsageEligibility->reportBlocked($business, $billingBlockCode);
            }

            $this->persistCustomerMessage(
                $conversation,
                $kind === 'image'
                    ? (trim((string) $caption) !== '' ? trim((string) $caption) : '[Customer sent an image]')
                    : '[Customer sent a voice message]',
                $providerMessageId,
                $event->id,
                extraMeta: [
                    'inbound_media_kind' => $kind,
                    'provider_media_id' => $providerMediaId,
                    'ai_suppressed' => true,
                    'chatbot_module_disabled' => ! $chatbotModuleEnabled,
                    'chatbot_not_active' => ! $chatbotActive,
                    'ai_eligibility_blocked' => $billingBlockCode !== null,
                    'ai_eligibility_code' => $billingBlockCode,
                    'ai_processing_complete' => true,
                ],
            );
            $this->missedWhilePaused->markIfChatbotInactive($conversation);

            return;
        }

        // Capture eligibility before media processing may request handover.
        $couldAutoReply = $conversation->fresh()->allowsAutomaticAiReplies()
            && $connection->allowsOutboundDispatch();

        try {
            $processed = $kind === 'image'
                ? $this->inboundMedia->processInboundImage(
                    $connection,
                    $conversation,
                    $business,
                    $providerMediaId,
                    $caption,
                    $providerMessageId,
                )
                : $this->inboundMedia->processInboundAudio(
                    $connection,
                    $conversation,
                    $business,
                    $providerMediaId,
                    $providerMessageId,
                );
        } catch (MediaException $e) {
            Log::warning('whatsapp_inbound_media_failed', [
                'conversation_id' => $conversation->id,
                'webhook_event_id' => $event->id,
                'kind' => $kind,
                'reason' => $e->reasonCode,
                'retryable' => $e->retryable,
            ]);

            if ($e->retryable) {
                throw new WhatsAppInboundAiRetryableException(
                    message: 'Transient WhatsApp inbound media failure; queue will retry.',
                    outcome: AiRequestOutcome::ConnectionError,
                    conversationId: (int) $conversation->id,
                    webhookEventId: (int) $event->id,
                    providerMessageId: $providerMessageId,
                    previous: $e,
                );
            }

            $this->persistCustomerMessage(
                $conversation,
                $kind === 'image' ? '[Customer sent an image]' : '[Customer sent a voice message]',
                $providerMessageId,
                $event->id,
                extraMeta: [
                    'inbound_media_failed' => true,
                    'failure_reason' => $e->reasonCode,
                    'ai_processing_complete' => true,
                ],
            );

            if ($conversation->fresh()->allowsAutomaticAiReplies()) {
                $this->handover->requestHandover(
                    $conversation->fresh(),
                    HandoverReason::ProviderFailure,
                    note: 'Inbound '.$kind.' media could not be retrieved or validated.',
                );
            }

            return;
        }

        // Successful image vision / audio transcription → ConversationManager pipeline.
        $feedsTextPipeline = ! ($processed['handover'] ?? false) && (
            ($kind === 'audio' && ! empty($processed['meta']['from_audio_transcription']))
            || ($kind === 'image' && ! empty($processed['meta']['from_image_vision']))
        );

        if ($feedsTextPipeline) {
            // Durable analysis checkpoint before ConversationManager: retries can resume
            // from persisted content/meta without re-running vision or transcription.
            $this->persistCustomerMessage(
                $conversation,
                $processed['text'],
                $providerMessageId,
                $event->id,
                extraMeta: $processed['meta'],
            );

            $this->handleTextInbound(
                $event,
                $connection,
                $conversation->fresh(),
                $processed['text'],
                $providerMessageId,
                recoveryFinalAttempt: $recoveryFinalAttempt,
                recovering: false,
                extraInboundMeta: $processed['meta'],
            );

            return;
        }

        $customer = $this->persistCustomerMessage(
            $conversation,
            $kind === 'image'
                ? (trim((string) $caption) !== '' ? trim((string) $caption) : '[Customer sent an image]')
                : '[Customer sent a voice message]',
            $providerMessageId,
            $event->id,
            extraMeta: array_merge($processed['meta'], [
                'ai_processing_complete' => true,
            ]),
        );

        // Always persist the customer-safe media reply when we already decided one,
        // even if processing requested handover (limitation / failure explanations).
        if (! $couldAutoReply && ! ($processed['handover'] ?? false)) {
            return;
        }

        if (trim((string) ($processed['text'] ?? '')) === '') {
            return;
        }

        // Media processing has already moved the conversation to needs_human, so the
        // dispatcher would cancel a plain auto-reply. Only a notice for a handover this
        // turn triggered (AI was in control on arrival) may be sent.
        $isHandoverNotice = $couldAutoReply && (bool) ($processed['handover'] ?? false);

        $assistant = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => $processed['text'],
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::LocalOnly,
            'metadata' => [
                'source' => 'whatsapp_webhook',
                'outcome' => 'success',
                'in_reply_to_message_id' => $customer->id,
                'media_reply' => true,
                'inbound_media_kind' => $kind,
                'handover_notice' => $isHandoverNotice,
            ],
        ]);

        if ($connection->allowsOutboundDispatch()) {
            $dispatched = $this->outbound->queueIfApplicable($assistant->fresh());
            $this->clearMissedMarkerIfAnswered($conversation, $dispatched);
        }
    }

    /**
     * A bot reply answers messages that arrived while the chatbot was paused.
     * A reply cancelled by a later pause, or one that failed to send, does not.
     */
    private function clearMissedMarkerIfAnswered(Conversation $conversation, Message $dispatched): void
    {
        if (! $dispatched->delivery_status?->isTerminalFailure()) {
            $this->missedWhilePaused->clear($conversation);
        }
    }

    /**
     * True when inbound media was already analysed into customer text (vision/transcription).
     */
    private function mediaTurnAlreadyAnalyzed(Message $inbound): bool
    {
        if ((bool) data_get($inbound->metadata, 'from_audio_transcription') === true) {
            return true;
        }

        if ((bool) data_get($inbound->metadata, 'from_image_vision') === true) {
            return true;
        }

        if ((bool) data_get($inbound->metadata, 'vision_processed') === true) {
            return true;
        }

        return false;
    }

    private function ensureOutboundForCompletedInbound(Message $inbound, PlatformConnection $connection): void
    {
        if ($inbound->role !== 'customer') {
            return;
        }

        $assistant = $this->findSuccessfulAssistantReply($inbound);
        if ($assistant === null) {
            return;
        }

        if (! $connection->allowsOutboundDispatch()) {
            return;
        }

        if (! $assistant->auto_reply) {
            $assistant->auto_reply = true;
            $assistant->save();
        }

        $customerText = trim((string) $inbound->content);
        $extraPhotoMessage = null;
        $conversation = $inbound->conversation ?? $assistant->conversation;
        if ($conversation !== null
            && $customerText !== ''
            && ! $this->shouldSkipProductImageOutboundForMediaTurn(
                $inbound->provider_message_id,
                (int) $connection->business_id,
                is_array($inbound->metadata) ? $inbound->metadata : [],
            )) {
            $extraPhotoMessage = $this->productImageOutbound->attachToAssistantReply(
                $connection,
                $conversation,
                $customerText,
                $assistant->fresh(),
            );
        }

        // queueIfApplicable preserves ambiguous-submission / already-accepted safeguards.
        $this->outbound->queueIfApplicable($assistant->fresh());

        if ($extraPhotoMessage !== null) {
            $this->outbound->queueIfApplicable($extraPhotoMessage->fresh());
        }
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

        // Intentional suppression system notice for this inbound turn.
        $suppressed = Message::query()
            ->where('conversation_id', $inbound->conversation_id)
            ->where('role', 'system')
            ->where('metadata->in_reply_to_message_id', $inbound->id)
            ->where('metadata->ai_suppressed', true)
            ->exists();

        return $suppressed;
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
     * Last line of defence: never handle another account's change under this tenant.
     *
     * @param  array<string, mixed>  $change
     */
    private function changeBelongsToConnection(array $change, PlatformConnection $connection): bool
    {
        $accountId = MetaWebhookAccountSplitter::changeAccountId($change);
        if ($accountId !== null && $accountId === (string) $connection->external_account_id) {
            return true;
        }

        Log::warning('whatsapp_webhook_change_account_mismatch', [
            'platform_connection_id' => $connection->id,
            'phone_number_id' => $accountId,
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
        try {
            return DB::transaction(function () use ($conversation, $text, $providerMessageId, $webhookEventId, $extraMeta): Message {
                if ($providerMessageId !== null) {
                    $existing = $this->findPersistedInbound($providerMessageId, (int) $conversation->business_id);
                    if ($existing !== null) {
                        if ($extraMeta !== []) {
                            $existing->metadata = array_merge($existing->metadata ?? [], $extraMeta);
                            $existing->save();
                        }

                        return $existing;
                    }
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
                $existing = $this->findPersistedInbound($providerMessageId, (int) $conversation->business_id);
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
        if ($providerMessageId !== null
            && $this->findPersistedInbound($providerMessageId, (int) $conversation->business_id) !== null) {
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
                    'ai_processing_complete' => true,
                ],
            ]);
        } catch (QueryException) {
            // Duplicate provider id — ignore.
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
            ->orderByDesc('id')
            ->first();

        if ($customer === null || filled($customer->provider_message_id)) {
            return;
        }

        try {
            $customer->provider_message_id = $providerMessageId;
            $customer->save();
        } catch (QueryException) {
            // Duplicate provider id — inbound already linked.
        }
    }

    private function logRecoveryAttempt(
        PlatformWebhookEvent $event,
        Conversation $conversation,
        string $providerMessageId,
        Message $existingInbound,
        bool $recoveryFinalAttempt,
    ): void {
        $attempts = (int) data_get($existingInbound->metadata, 'ai_recovery_attempts', 0) + 1;

        try {
            $existingInbound->metadata = array_merge($existingInbound->metadata ?? [], [
                'ai_recovery_attempts' => $attempts,
                'ai_recovery_last_webhook_event_id' => $event->id,
            ]);
            $existingInbound->save();
        } catch (Throwable) {
            // Diagnostics must not break recovery.
        }

        Log::info('whatsapp_inbound_ai_recovery_attempt', [
            'conversation_id' => $conversation->id,
            'webhook_event_id' => $event->id,
            'provider_message_id' => $providerMessageId,
            'customer_message_id' => $existingInbound->id,
            'ai_recovery_attempts' => $attempts,
            'recovery_final_attempt' => $recoveryFinalAttempt,
            'prior_ai_outcome' => data_get($existingInbound->metadata, 'ai_outcome'),
        ]);
    }

    private function isRetryableFailure(Throwable $e): bool
    {
        if ($e instanceof AiGatewayException) {
            return $e->isRetryable();
        }

        if ($e instanceof WhatsAppInboundAiRetryableException) {
            return true;
        }

        $previous = $e->getPrevious();
        if ($previous instanceof AiGatewayException) {
            return $previous->isRetryable();
        }

        $outcome = $this->resolveOutcome($e);

        return in_array($outcome, [
            AiRequestOutcome::Timeout,
            AiRequestOutcome::RateLimited,
            AiRequestOutcome::ProviderError,
            AiRequestOutcome::ConnectionError,
        ], true);
    }

    private function resolveOutcome(Throwable $e): AiRequestOutcome
    {
        if ($e instanceof AiGatewayException) {
            return $e->outcome;
        }

        if ($e instanceof WhatsAppInboundAiRetryableException) {
            return $e->outcome;
        }

        $previous = $e->getPrevious();
        if ($previous instanceof AiGatewayException) {
            return $previous->outcome;
        }

        if (preg_match('/outcome=([a-z_]+)/', $e->getMessage(), $matches) === 1) {
            return AiRequestOutcome::tryFrom($matches[1]) ?? AiRequestOutcome::Unknown;
        }

        return AiRequestOutcome::Unknown;
    }

    private function redact(string $value): string
    {
        $value = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $value) ?? $value;
        $value = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $value) ?? $value;
        $value = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;

        return $value;
    }
}
