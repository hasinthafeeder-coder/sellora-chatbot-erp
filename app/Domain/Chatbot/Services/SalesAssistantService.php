<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Services\PromptLoader;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Data\SalesAssistantResult;
use App\Domain\Chatbot\Data\SalesContext;
use App\Domain\Chatbot\Support\CustomerReplyLanguage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Tenant sales-assistant generation boundary.
 *
 * Accepts trusted server-side Business + optional conversation id.
 * Customer messages and tenant FAQ/instruction text are untrusted content.
 * Does not write orders, mutate inventory, or expose provider credentials.
 * Provider HTTP goes through the shared AI gateway (timeouts/retries/telemetry).
 */
class SalesAssistantService
{
    public function __construct(
        private readonly AiGatewayInterface $gateway,
        private readonly PromptLoader $prompts,
        private readonly SalesContextService $salesContext,
        private readonly FaqLearningService $faqLearning,
        private readonly CustomerReplyLanguage $replyLanguage,
    ) {}

    /**
     * @param  list<array{role: string, text: string}>  $history
     */
    public function generateReply(
        Business $business,
        string $customerMessage,
        array $history = [],
        ?int $conversationId = null,
        ?string $replyKey = null,
        ?string $languageSource = null,
    ): SalesAssistantResult {
        $requestId = (string) Str::uuid();
        $model = (string) config('ai.gemini.model');
        $context = $this->salesContext->buildForBusiness($business);
        $systemPrompt = $this->buildSystemPrompt($context);
        $catalogNames = $this->replyLanguage->catalogNames($context);
        $customerLanguageText = $languageSource !== null && trim($languageSource) !== ''
            ? $languageSource
            : $customerMessage;

        $attributionBase = [
            'business_id' => (int) $business->id,
            'conversation_id' => $conversationId,
            'provider' => (string) config('ai.default', 'gemini'),
            'model' => $model,
            'request_id' => $requestId,
            'provider_usage' => null,
            'error_class' => null,
            'attempt_count' => null,
            'duration_ms' => null,
        ];

        try {
            $result = $this->gateway->generate(new AiGatewayRequest(
                systemPrompt: $systemPrompt,
                userMessage: $customerMessage,
                history: $history,
                model: $model,
                correlationId: $requestId,
                businessId: (int) $business->id,
                conversationId: $conversationId,
                replyKey: $replyKey,
                purpose: 'sales_reply',
            ));
        } catch (AiGatewayException $e) {
            // Gateway already recorded ai.gateway.request telemetry. Preserve safe
            // diagnostic fields so ConversationManager / chat API can log outcomes
            // without exposing prompts, credentials, or raw provider payloads.
            return new SalesAssistantResult(
                success: false,
                reply: 'The response could not be generated right now. Please try again in a moment.',
                attribution: array_merge($attributionBase, [
                    'outcome' => $e->outcome->value,
                    'error_class' => class_basename($e),
                    'provider' => $e->provider !== '' ? $e->provider : $attributionBase['provider'],
                    'model' => $e->model ?? $model,
                    'http_status' => $e->httpStatus,
                    'retryable' => $e->isRetryable(),
                    'billing_block_code' => $e->billingBlockCode,
                    // Categorical only — detailed (already-redacted) text lives in ai.gateway.request.
                    'error_code' => $this->categoricalErrorCode($e->outcome, $e->httpStatus),
                    'duration_ms' => null,
                    'attempt_count' => null,
                ]),
            );
        } catch (Throwable $e) {
            Log::warning('chat.sales_assistant.unexpected_failure', [
                'business_id' => (int) $business->id,
                'conversation_id' => $conversationId,
                'request_id' => $requestId,
                'provider' => $attributionBase['provider'],
                'model' => $model,
                'outcome' => AiRequestOutcome::Unknown->value,
                'error_class' => class_basename($e),
            ]);

            return new SalesAssistantResult(
                success: false,
                reply: 'The response could not be generated right now. Please try again in a moment.',
                attribution: array_merge($attributionBase, [
                    'outcome' => AiRequestOutcome::Unknown->value,
                    'error_class' => class_basename($e),
                    'http_status' => null,
                    'retryable' => false,
                    'error_code' => $this->categoricalErrorCode(AiRequestOutcome::Unknown, null),
                ]),
            );
        }

        $parsed = $this->faqLearning->parseKnowledgeGapMarker($result->text);
        $reply = $parsed['reply'];
        $attribution = array_merge($attributionBase, $result->attribution(), [
            'business_id' => (int) $business->id,
            'conversation_id' => $conversationId,
            'knowledge_gap' => $parsed['knowledge_gap'],
            'answer_source' => 'ai_generated',
            'language_regenerated' => false,
        ]);

        if ($this->replyLanguage->passes($customerLanguageText, $reply, $catalogNames)) {
            return new SalesAssistantResult(
                success: true,
                reply: $reply,
                attribution: $attribution,
            );
        }

        $regenerated = $this->regenerateForLanguage(
            business: $business,
            customerMessage: $customerMessage,
            history: $history,
            conversationId: $conversationId,
            replyKey: $replyKey,
            model: $model,
            systemPrompt: $systemPrompt,
            customerLanguageText: $customerLanguageText,
            catalogNames: $catalogNames,
            attributionBase: $attributionBase,
        );

        if ($regenerated !== null) {
            return $regenerated;
        }

        return new SalesAssistantResult(
            success: false,
            reply: 'A human teammate will continue this conversation. Automated AI replies are paused.',
            attribution: array_merge($attribution, [
                'outcome' => CustomerReplyLanguage::OUTCOME,
                'retryable' => false,
                'language_regenerated' => true,
            ]),
        );
    }

    /**
     * One extra sales call after a language/script mismatch. Null means the
     * second reply also failed the check, or the provider failed.
     *
     * @param  list<array{role: string, text: string}>  $history
     * @param  list<string>  $catalogNames
     * @param  array<string, mixed>  $attributionBase
     */
    private function regenerateForLanguage(
        Business $business,
        string $customerMessage,
        array $history,
        ?int $conversationId,
        ?string $replyKey,
        string $model,
        string $systemPrompt,
        string $customerLanguageText,
        array $catalogNames,
        array $attributionBase,
    ): ?SalesAssistantResult {
        $requestId = (string) Str::uuid();

        try {
            $result = $this->gateway->generate(new AiGatewayRequest(
                systemPrompt: $systemPrompt."\n\nThe previous reply used the wrong language or script. Reply again in the customer's language and script. Keep product names, variant names, and SKUs exactly as listed. Do not use Kannada. Use Tamil only if the customer wrote Tamil.",
                userMessage: $customerMessage,
                history: $history,
                model: $model,
                correlationId: $requestId,
                businessId: (int) $business->id,
                conversationId: $conversationId,
                replyKey: $replyKey,
                purpose: 'sales_reply',
            ));
        } catch (Throwable $e) {
            Log::warning('chat.sales_assistant.language_regenerate_failed', [
                'business_id' => (int) $business->id,
                'conversation_id' => $conversationId,
                'request_id' => $requestId,
                'error_class' => class_basename($e),
            ]);

            return null;
        }

        $parsed = $this->faqLearning->parseKnowledgeGapMarker($result->text);
        $reply = $parsed['reply'];

        if (! $this->replyLanguage->passes($customerLanguageText, $reply, $catalogNames)) {
            return null;
        }

        return new SalesAssistantResult(
            success: true,
            reply: $reply,
            attribution: array_merge($attributionBase, $result->attribution(), [
                'business_id' => (int) $business->id,
                'conversation_id' => $conversationId,
                'request_id' => $requestId,
                'knowledge_gap' => $parsed['knowledge_gap'],
                'answer_source' => 'ai_generated',
                'language_regenerated' => true,
            ]),
        );
    }

    /**
     * Build system prompt with clear untrusted-content boundaries.
     */
    public function buildSystemPrompt(SalesContext $context): string
    {
        $base = $this->prompts->load('sales', 'sales_agent_tenant_v1');
        $facts = $this->salesContext->renderPromptContext($context);

        return trim($base)."\n\n".$facts;
    }

    /**
     * Fail hard when generation is required to throw (staff chat compatibility path).
     *
     * @param  list<array{role: string, text: string}>  $history
     *
     * @throws RuntimeException
     */
    public function generateReplyOrFail(
        Business $business,
        string $customerMessage,
        array $history = [],
        ?int $conversationId = null,
    ): SalesAssistantResult {
        $result = $this->generateReply($business, $customerMessage, $history, $conversationId);

        if ($result->failed()) {
            $outcome = $result->attribution['outcome'] ?? 'failure';
            $errorClass = $result->attribution['error_class'] ?? 'unknown';

            throw new RuntimeException(
                'Failed to generate assistant response: provider failure ('.$errorClass.'; outcome='.$outcome.').'
            );
        }

        return $result;
    }

    private function categoricalErrorCode(AiRequestOutcome $outcome, ?int $httpStatus): string
    {
        return $httpStatus !== null
            ? $outcome->value.'.http_'.$httpStatus
            : $outcome->value;
    }
}
