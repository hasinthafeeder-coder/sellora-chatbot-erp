<?php

namespace App\Domain\Conversations\Services;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Support\AiReplyKey;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\AiUsageEligibilityService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Services\ChatOrderProposalPipeline;
use App\Domain\Chatbot\Services\FaqLearningService;
use App\Domain\Chatbot\Services\SalesAssistantService;
use App\Domain\Chatbot\Services\SalesContextService;
use App\Domain\Chatbot\Support\CustomerReplyLanguage;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Services\ConversationFollowUpService;
use App\Domain\Security\Services\SecurityAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Orchestrates staff-session / inbound customer turns.
 *
 * AI replies are suppressed while the conversation is under human control.
 * Business identity comes from the authorized conversation record.
 * Task 36 may create a `proposed` order after a successful assistant reply;
 * confirmation / stock deduction remain blocked (Task 32).
 */
class ConversationManager
{
    public function __construct(
        private readonly SalesAssistantService $salesAssistant,
        private readonly HumanHandoverService $handover,
        private readonly AiUsageBillingService $aiUsageBilling,
        private readonly AiUsageEligibilityService $aiUsageEligibility,
        private readonly ChatOrderProposalPipeline $orderProposalPipeline,
        private readonly FaqLearningService $faqLearning,
        private readonly SecurityAuditLogger $securityAudit,
        private readonly ConversationFollowUpService $followUps,
        private readonly CustomerReplyLanguage $replyLanguage,
        private readonly SalesContextService $salesContext,
    ) {}

    /**
     * Handle one customer turn and return the persisted assistant/system message.
     *
     * @throws RuntimeException when the AI provider fails after the customer message is stored
     *                          and the conversation still allows AI replies
     *
     * @param  array<string, mixed>  $inboundMeta
     */
    public function handleCustomerMessage(
        Conversation $conversation,
        string $content,
        string $source = 'chat_api',
        array $inboundMeta = [],
    ): Message {
        $business = $this->requireConversationBusiness($conversation);

        // Queue / webhook retries: reuse an existing inbound customer row when present.
        // If a successful assistant reply already exists, return it without calling AI
        // again (prevents duplicate customer-visible messages and duplicate billing).
        $customerMessage = $this->resolveCustomerMessageForTurn(
            $conversation,
            $content,
            $source,
            $inboundMeta,
        );

        // Cancel obsolete automated nudges when the customer replies.
        $this->followUps->markCustomerActivity($conversation->fresh() ?? $conversation);

        $existingAssistant = $this->findAssistantReplyTo($customerMessage);
        if ($existingAssistant !== null) {
            // Prior successful turn already owned reply (+ optional Task 36 attempt).
            // Do not re-call AI (sales or extraction) on webhook/outbound retries.
            return $existingAssistant;
        }

        $conversation->forceFill(['last_message_at' => now()])->save();

        if ($this->customerRequestedHuman($content) && $conversation->allowsAutomaticAiReplies()) {
            $this->handover->requestHandover(
                $conversation,
                HandoverReason::CustomerRequested,
                note: 'Deterministic phrase detection on customer message.',
            );
            $conversation->refresh();
        }

        if (! $conversation->fresh()->allowsAutomaticAiReplies()) {
            return $conversation->messages()->create([
                'role' => 'system',
                'visibility' => MessageVisibility::Customer,
                'content' => 'A human teammate will continue this conversation. Automated AI replies are paused.',
                'metadata' => [
                    'ai_suppressed' => true,
                    'in_reply_to_message_id' => $customerMessage->id,
                    'conversation_status' => $conversation->fresh()->status?->value,
                ],
            ]);
        }

        // If an assistant reply was persisted for this customer message (e.g. prior
        // attempt that failed after AI success), reuse it — never re-call the provider.
        $priorAssistant = $this->findAssistantReplyTo($customerMessage);
        if ($priorAssistant !== null) {
            return $priorAssistant;
        }

        // High-confidence owner-approved FAQ match: reply without calling the AI provider.
        $faqMatch = $this->faqLearning->matchActiveFaq($business, $content);
        if ($faqMatch->matched() && $faqMatch->faq !== null) {
            $catalogNames = $this->replyLanguage->catalogNames(
                $this->salesContext->buildForBusiness($business),
            );
            $languageSource = $this->replyLanguage->languageSource($content, $inboundMeta);

            if ($this->replyLanguage->passes($languageSource, (string) $faqMatch->faq->answer, $catalogNames)) {
                return $this->persistApprovedFaqReply(
                    $conversation,
                    $customerMessage,
                    $business,
                    $faqMatch->faq->id,
                    $faqMatch->faq->answer,
                    $faqMatch->method,
                    $faqMatch->score,
                );
            }
        }

        /*
         | Eligibility + provider call share a finite-allowance generation guard
         | when enforcement is on, so concurrent hard-capped tenants cannot both
         | observe remaining=1 and race past the cap. Enforcement-off behavior is
         | unchanged (evaluate still reports gaps without blocking).
         */
        return $this->aiUsageEligibility->withGenerationEligibility(
            $business,
            function (array $eligibility) use (
                $conversation,
                $customerMessage,
                $business,
                $content,
                $source,
                $inboundMeta,
            ): Message {
                if (! $eligibility['eligible']) {
                    return $this->persistEligibilityBlockedReply(
                        $conversation,
                        $customerMessage,
                        $business,
                        $eligibility,
                        $source,
                    );
                }

                return $this->generateAndPersistAssistantReply(
                    $conversation,
                    $customerMessage,
                    $business,
                    $content,
                    $source,
                    $inboundMeta,
                );
            },
        );
    }

    /**
     * @param  array<string, mixed>  $eligibility
     */
    private function persistEligibilityBlockedReply(
        Conversation $conversation,
        Message $customerMessage,
        Business $business,
        array $eligibility,
        string $source,
    ): Message {
        $this->securityAudit->record(
            'ai.eligibility_blocked',
            business: $business,
            metadata: [
                'conversation_id' => $conversation->id,
                'customer_message_id' => $customerMessage->id,
                'code' => $eligibility['code'],
                'source' => $source,
            ],
        );

        Log::info('chat.ai_eligibility_blocked', [
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'code' => $eligibility['code'],
            'source' => $source,
        ]);

        $this->aiUsageEligibility->reportBlocked($business, (string) $eligibility['code']);

        return $conversation->messages()->create([
            'role' => 'system',
            'visibility' => MessageVisibility::Customer,
            'content' => $eligibility['customer_message']
                ?? 'Automated AI replies are temporarily unavailable for this business.',
            'metadata' => [
                'ai_suppressed' => true,
                'ai_eligibility_blocked' => true,
                'ai_eligibility_code' => $eligibility['code'],
                'in_reply_to_message_id' => $customerMessage->id,
                'outcome' => 'eligibility_blocked',
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $inboundMeta
     */
    private function generateAndPersistAssistantReply(
        Conversation $conversation,
        Message $customerMessage,
        Business $business,
        string $content,
        string $source,
        array $inboundMeta,
    ): Message {
        $history = $conversation->messages()
            ->where('visibility', MessageVisibility::Customer->value)
            ->where('id', '<', $customerMessage->id)
            ->whereIn('role', ['customer', 'assistant', 'human'])
            ->orderBy('id')
            ->get();

        $geminiHistory = $this->mapHistoryForGemini($history);

        $languageSource = $this->replyLanguage->languageSource($content, $inboundMeta);

        $result = $this->salesAssistant->generateReply(
            $business,
            $content,
            $geminiHistory,
            (int) $conversation->id,
            AiReplyKey::for($customerMessage->provider_message_id, (int) $customerMessage->id),
            $languageSource,
        );

        if ($result->failed() && ($result->attribution['outcome'] ?? null) === CustomerReplyLanguage::OUTCOME) {
            return $this->persistLanguageHandover($conversation, $customerMessage);
        }

        // Credits or the subscription ran out after the first check: pause like that check
        // does, instead of handing the chat to staff as a provider failure.
        $billingBlockCode = $result->attribution['billing_block_code'] ?? null;
        if ($result->failed() && is_string($billingBlockCode)) {
            return $this->persistEligibilityBlockedReply(
                $conversation,
                $customerMessage,
                $business,
                ['code' => $billingBlockCode, 'customer_message' => null],
                $source,
            );
        }

        if ($result->failed()) {
            $outcome = AiRequestOutcome::tryFrom((string) ($result->attribution['outcome'] ?? ''))
                ?? AiRequestOutcome::Unknown;
            $retryable = array_key_exists('retryable', $result->attribution)
                ? (bool) $result->attribution['retryable']
                : $this->isRetryableAiOutcome($outcome);
            $httpStatus = isset($result->attribution['http_status']) && is_numeric($result->attribution['http_status'])
                ? (int) $result->attribution['http_status']
                : null;
            $requestId = isset($result->attribution['request_id']) && is_string($result->attribution['request_id'])
                ? $result->attribution['request_id']
                : null;
            $deferHandover = $source === 'whatsapp_webhook'
                && $retryable
                && ! (bool) ($inboundMeta['ai_recovery_final_attempt'] ?? false);

            $customerMessage->update([
                'metadata' => array_merge($customerMessage->metadata ?? [], [
                    'ai_error' => true,
                    'ai_error_message' => 'provider failure ('.$outcome->value.')',
                    'ai_outcome' => $outcome->value,
                    'ai_retryable' => $retryable,
                    'ai_handover_deferred' => $deferHandover,
                    'ai_request_id' => $requestId,
                    'ai_http_status' => $httpStatus,
                ]),
            ]);

            Log::warning('chat.assistant_generation_failed', [
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'customer_message_id' => $customerMessage->id,
                'source' => $source,
                'request_id' => $requestId,
                'provider' => (string) ($result->attribution['provider'] ?? 'unknown'),
                'model' => isset($result->attribution['model']) ? (string) $result->attribution['model'] : null,
                'outcome' => $outcome->value,
                'http_status' => $httpStatus,
                'retryable' => $retryable,
                'error_class' => $result->attribution['error_class'] ?? null,
                'error_code' => isset($result->attribution['error_code'])
                    ? mb_substr((string) $result->attribution['error_code'], 0, 180)
                    : null,
                'handover_deferred' => $deferHandover,
            ]);

            if (! $deferHandover) {
                $this->handover->requestHandover(
                    $conversation->fresh(),
                    HandoverReason::ProviderFailure,
                    note: 'AI provider failure triggered deterministic human attention.',
                );
            }

            throw new AiGatewayException(
                message: 'Failed to generate assistant response: provider failure (outcome='.$outcome->value.').',
                outcome: $outcome,
                retryable: $retryable,
                httpStatus: $httpStatus,
                provider: (string) ($result->attribution['provider'] ?? 'unknown'),
                model: isset($result->attribution['model']) ? (string) $result->attribution['model'] : null,
            );
        }

        /*
         | Serialize assistant persistence per customer turn. Concurrent webhook/
         | recovery workers may both obtain a successful AI result; locking the
         | inbound customer row prevents duplicate assistant messages and bills.
         | AI HTTP stays outside this transaction.
         */
        $assistant = DB::transaction(function () use ($conversation, $customerMessage, $result, $business): Message {
            Message::query()->whereKey($customerMessage->id)->lockForUpdate()->firstOrFail();

            $raceAssistant = $this->findAssistantReplyTo($customerMessage);
            if ($raceAssistant !== null) {
                return $raceAssistant;
            }

            if ((bool) data_get($customerMessage->fresh()->metadata, 'ai_error') === true) {
                $customerMessage->update([
                    'metadata' => array_merge($customerMessage->fresh()->metadata ?? [], [
                        'ai_error' => false,
                        'ai_recovered' => true,
                        'ai_error_message' => null,
                    ]),
                ]);
            }

            $assistant = $conversation->messages()->create([
                'role' => 'assistant',
                'visibility' => MessageVisibility::Customer,
                'content' => $result->reply,
                'metadata' => [
                    'provider' => $result->attribution['provider'],
                    'model' => $result->attribution['model'],
                    'request_id' => $result->attribution['request_id'],
                    'outcome' => $result->attribution['outcome'],
                    'provider_usage' => $result->attribution['provider_usage'],
                    'attempt_count' => $result->attribution['attempt_count'] ?? null,
                    'duration_ms' => $result->attribution['duration_ms'] ?? null,
                    'provider_request_id' => $result->attribution['provider_request_id'] ?? null,
                    'in_reply_to_message_id' => $customerMessage->id,
                    'answer_source' => $result->attribution['answer_source'] ?? 'ai_generated',
                    'knowledge_gap' => $result->attribution['knowledge_gap'] ?? null,
                ],
            ]);

            $conversation->forceFill(['last_message_at' => now()])->save();

            /*
             | Hybrid AI usage becomes billable only after a successful customer-visible
             | assistant reply is persisted — not on webhook status, inbound ingest,
             | queue dispatch, or human/system messages. Billing failures are logged for
             | reconciliation and must not break the customer reply path.
             | Failed AI attempts never reach this path.
             */
            try {
                $this->aiUsageBilling->recordSuccessfulAiReply($business, $assistant);
            } catch (Throwable $billingError) {
                Log::warning('billing.usage.ai_reply_record_failed', [
                    'business_id' => $business->id,
                    'message_id' => $assistant->id,
                    'conversation_id' => $conversation->id,
                    'error_class' => class_basename($billingError),
                ]);
            }

            return $assistant;
        });

        $this->maybeCaptureKnowledgeGap(
            $business,
            $conversation,
            $customerMessage,
            $content,
            $assistant,
            $result->attribution['knowledge_gap'] ?? null,
        );

        $this->maybeAttemptOrderProposal(
            $business,
            $conversation,
            $customerMessage,
            $assistant,
            $geminiHistory,
        );

        return $assistant->fresh();
    }

    /**
     * Soft Task 36 proposal attempt. Never blocks the customer-visible reply path.
     *
     * @param  list<array{role: string, text: string}>  $history
     */
    private function maybeAttemptOrderProposal(
        Business $business,
        Conversation $conversation,
        Message $customerMessage,
        Message $assistantMessage,
        array $history = [],
    ): void {
        if ((bool) data_get($assistantMessage->metadata, 'order_proposal.attempted')) {
            return;
        }

        if ((int) data_get($assistantMessage->metadata, 'in_reply_to_message_id') !== (int) $customerMessage->id) {
            return;
        }

        try {
            $this->orderProposalPipeline->attemptAfterAssistantReply(
                $business,
                $conversation->fresh(),
                $customerMessage->fresh(),
                $assistantMessage->fresh(),
                $history,
            );
        } catch (Throwable $proposalError) {
            Log::warning('chat.order_proposal.after_reply_failed', [
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'assistant_message_id' => $assistantMessage->id,
                'error_class' => class_basename($proposalError),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $inboundMeta
     */
    private function resolveCustomerMessageForTurn(
        Conversation $conversation,
        string $content,
        string $source,
        array $inboundMeta,
    ): Message {
        $providerMessageId = $inboundMeta['provider_message_id'] ?? null;
        if (is_string($providerMessageId) && $providerMessageId !== '') {
            $existing = Message::query()
                ->where('provider_message_id', $providerMessageId)
                ->whereHas('conversation', fn ($query) => $query->where('business_id', $conversation->business_id))
                ->where('role', 'customer')
                ->orderBy('id')
                ->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            return $conversation->messages()->create([
                'role' => 'customer',
                'visibility' => MessageVisibility::Customer,
                'content' => $content,
                'provider_message_id' => is_string($providerMessageId) && $providerMessageId !== ''
                    ? $providerMessageId
                    : null,
                'metadata' => array_merge([
                    'source' => $source,
                ], $inboundMeta),
            ]);
        } catch (Throwable $e) {
            if (is_string($providerMessageId) && $providerMessageId !== '') {
                $existing = Message::query()
                    ->where('provider_message_id', $providerMessageId)
                    ->whereHas('conversation', fn ($query) => $query->where('business_id', $conversation->business_id))
                    ->where('role', 'customer')
                    ->orderBy('id')
                    ->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $e;
        }
    }

    private function findAssistantReplyTo(Message $customerMessage): ?Message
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

    /**
     * Persist a customer-visible reply from an owner-approved active FAQ.
     *
     * Outcome is `approved_faq` (not AI `success`) so AI usage billing does not apply.
     */
    private function persistApprovedFaqReply(
        Conversation $conversation,
        Message $customerMessage,
        Business $business,
        int $faqId,
        string $answer,
        string $matchMethod,
        float $matchScore,
    ): Message {
        $assistant = DB::transaction(function () use (
            $conversation,
            $customerMessage,
            $faqId,
            $answer,
            $matchMethod,
            $matchScore,
        ): Message {
            Message::query()->whereKey($customerMessage->id)->lockForUpdate()->firstOrFail();

            $raceAssistant = $this->findAssistantReplyTo($customerMessage);
            if ($raceAssistant !== null) {
                return $raceAssistant;
            }

            $assistant = $conversation->messages()->create([
                'role' => 'assistant',
                'visibility' => MessageVisibility::Customer,
                'content' => $answer,
                'metadata' => [
                    'outcome' => 'approved_faq',
                    'answer_source' => 'approved_faq',
                    'faq_id' => $faqId,
                    'faq_match_method' => $matchMethod,
                    'faq_match_score' => $matchScore,
                    'in_reply_to_message_id' => $customerMessage->id,
                    'provider' => null,
                    'model' => null,
                    'request_id' => null,
                ],
            ]);

            $conversation->forceFill(['last_message_at' => now()])->save();

            return $assistant;
        });

        try {
            $faq = $this->faqLearning->findFaqForBusiness($business, $faqId);
            if ($faq !== null) {
                $this->faqLearning->recordSuccessfulFaqUsage($faq, $business);
            }
        } catch (Throwable $usageError) {
            Log::warning('faq.usage_record_failed', [
                'business_id' => $business->id,
                'faq_id' => $faqId,
                'message_id' => $assistant->id,
                'error_class' => class_basename($usageError),
            ]);
        }

        return $assistant->fresh();
    }

    private function maybeCaptureKnowledgeGap(
        Business $business,
        Conversation $conversation,
        Message $customerMessage,
        string $content,
        Message $assistantMessage,
        mixed $knowledgeGap,
    ): void {
        if ($knowledgeGap !== true) {
            return;
        }

        if ((bool) data_get($assistantMessage->metadata, 'ai_suppressed') === true) {
            return;
        }

        if ($this->faqLearning->isSmallTalk($content)) {
            return;
        }

        try {
            $this->faqLearning->captureUnansweredQuestion(
                $business,
                $content,
                $conversation,
                $customerMessage,
                captureReason: 'knowledge_gap',
            );
        } catch (Throwable $captureError) {
            Log::warning('faq.pending_capture_failed', [
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'message_id' => $customerMessage->id,
                'error_class' => class_basename($captureError),
            ]);
        }
    }

    private function persistLanguageHandover(Conversation $conversation, Message $customerMessage): Message
    {
        if ($conversation->fresh()?->allowsAutomaticAiReplies()) {
            $this->handover->requestHandover(
                $conversation->fresh(),
                HandoverReason::AiUncertain,
                note: 'Assistant reply failed the language and script check after one regenerate.',
            );
        }

        return $conversation->messages()->create([
            'role' => 'system',
            'visibility' => MessageVisibility::Customer,
            'content' => 'A human teammate will continue this conversation. Automated AI replies are paused.',
            'metadata' => [
                'ai_suppressed' => true,
                'language_mismatch' => true,
                'in_reply_to_message_id' => $customerMessage->id,
                'conversation_status' => $conversation->fresh()->status?->value,
                'outcome' => CustomerReplyLanguage::OUTCOME,
            ],
        ]);
    }

    private function customerRequestedHuman(string $content): bool
    {
        $normalized = mb_strtolower($content);

        $phrases = [
            'speak to a human',
            'talk to a human',
            'human agent',
            'real person',
            'customer service',
            'speak to someone',
            'talk to someone',
            'human please',
            'agent please',
            'කතා කරන්න',
        ];

        foreach ($phrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private function requireConversationBusiness(Conversation $conversation): Business
    {
        $business = $conversation->business;

        if ($business === null && $conversation->business_id !== null) {
            $business = Business::query()->whereKey($conversation->business_id)->first();
        }

        if ($business === null) {
            throw new RuntimeException('Conversation is missing a trusted business ownership record.');
        }

        return $business;
    }

    private function safeErrorMessage(Throwable $e): string
    {
        $message = $e->getMessage();
        $message = preg_replace('/([?&]key=)[^&\s]+/i', '$1[REDACTED]', $message) ?? $message;
        $message = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $message) ?? $message;

        return $message;
    }

    private function isRetryableAiOutcome(AiRequestOutcome $outcome): bool
    {
        return in_array($outcome, [
            AiRequestOutcome::Timeout,
            AiRequestOutcome::RateLimited,
            AiRequestOutcome::ProviderError,
            AiRequestOutcome::ConnectionError,
        ], true);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Message>  $history
     * @return list<array{role: string, text: string}>
     */
    private function mapHistoryForGemini($history): array
    {
        $mapped = [];

        foreach ($history as $message) {
            $role = match ($message->role) {
                'customer' => 'user',
                'assistant', 'human' => 'model',
                default => null,
            };

            if ($role === null) {
                continue;
            }

            $mapped[] = [
                'role' => $role,
                'text' => $message->content,
            ];
        }

        return $mapped;
    }
}
