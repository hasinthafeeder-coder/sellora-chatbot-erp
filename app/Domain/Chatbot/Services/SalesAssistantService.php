<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Services\PromptLoader;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Data\SalesAssistantResult;
use App\Domain\Chatbot\Data\SalesContext;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Tenant sales-assistant generation boundary.
 *
 * Accepts trusted server-side Business + optional conversation id.
 * Customer messages and tenant FAQ/instruction text are untrusted content.
 * Does not write orders, mutate inventory, or expose provider credentials.
 */
class SalesAssistantService
{
    public function __construct(
        private readonly AIProviderInterface $ai,
        private readonly PromptLoader $prompts,
        private readonly SalesContextService $salesContext,
    ) {}

    /**
     * @param  list<array{role: string, text: string}>  $history
     */
    public function generateReply(
        Business $business,
        string $customerMessage,
        array $history = [],
        ?int $conversationId = null,
    ): SalesAssistantResult {
        $requestId = (string) Str::uuid();
        $model = (string) config('ai.gemini.model');
        $context = $this->salesContext->buildForBusiness($business);
        $systemPrompt = $this->buildSystemPrompt($context);

        $attributionBase = [
            'business_id' => (int) $business->id,
            'conversation_id' => $conversationId,
            'provider' => $this->ai->name(),
            'model' => $model,
            'request_id' => $requestId,
            'provider_usage' => null,
            'error_class' => null,
        ];

        try {
            $reply = $this->ai->generate(
                $systemPrompt,
                $customerMessage,
                [
                    'history' => $history,
                    'model' => $model,
                ]
            );
        } catch (Throwable $e) {
            return new SalesAssistantResult(
                success: false,
                reply: 'I could not generate a reply right now. A human teammate can help if you prefer.',
                attribution: array_merge($attributionBase, [
                    'outcome' => 'failure',
                    'error_class' => class_basename($e),
                ]),
            );
        }

        return new SalesAssistantResult(
            success: true,
            reply: $reply,
            attribution: array_merge($attributionBase, [
                'outcome' => 'success',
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
            throw new RuntimeException(
                'Failed to generate assistant response: provider failure ('.$result->attribution['error_class'].').'
            );
        }

        return $result;
    }
}
