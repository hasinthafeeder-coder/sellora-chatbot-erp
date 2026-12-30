<?php

namespace App\Domain\Chatbot\Benchmark;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Services\AiCostCalculator;
use App\Domain\AI\Services\PromptLoader;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Services\ChatOrderProposalPipeline;
use App\Domain\Chatbot\Services\FaqLearningService;
use App\Domain\Chatbot\Services\SalesAssistantService;
use App\Domain\Chatbot\Services\SalesContextService;
use App\Domain\Media\Support\InboundMediaPrompts;
use Brick\Math\BigDecimal;
use Illuminate\Support\Sleep;

/**
 * Answers one test message with one model, using the live prompts and the same
 * sequence of calls as a real reply: media analysis, sales reply, order extraction.
 *
 * Calls the provider directly instead of AiGateway, so it writes no messages,
 * orders, telemetry or credit charges. It only reads the chosen business.
 */
class AiBenchmarkRunner
{
    private const MAX_RATE_LIMIT_RETRIES = 3;

    public function __construct(
        private readonly AIProviderInterface $provider,
        private readonly AiCostCalculator $costs,
        private readonly PromptLoader $prompts,
        private readonly SalesContextService $salesContext,
        private readonly SalesAssistantService $salesAssistant,
        private readonly ChatOrderProposalPipeline $orderPipeline,
        private readonly FaqLearningService $faqLearning,
    ) {}

    /**
     * Number of AI calls one case makes per model.
     *
     * @param  array<string, mixed>  $case
     */
    public static function callsFor(array $case): int
    {
        return $case['type'] === 'text' ? 2 : 3;
    }

    /**
     * Short reason why a model cannot be used, or null when it responds.
     */
    public function unavailableReason(string $model): ?string
    {
        try {
            $this->provider->complete('Reply with the single word OK.', 'ping', ['model' => $model]);
        } catch (AiGatewayException $e) {
            $status = $e->httpStatus;

            return $e->outcome === AiRequestOutcome::Configuration
                || ($status !== null && $status >= 400 && $status < 500 && $status !== 429)
                    ? $e->getMessage()
                    : null;
        }

        return null;
    }

    /**
     * System prompts are built once per run so every model gets identical input.
     *
     * @return array{sales: string, vision: string, extraction: string, transcription: string}
     */
    public function systemPrompts(Business $business): array
    {
        $context = $this->salesContext->buildForBusiness($business);

        return [
            'sales' => $this->salesAssistant->buildSystemPrompt($context),
            'vision' => InboundMediaPrompts::visionSystemPrompt($this->salesContext->renderPromptContext($context)),
            'extraction' => $this->orderPipeline->buildExtractionSystemPrompt($business),
            'transcription' => $this->prompts->load('transcription', 'voice_note_v1'),
        ];
    }

    /**
     * @param  array{sales: string, vision: string, extraction: string, transcription: string}  $prompts
     * @param  array<string, mixed>  $case
     * @return array{
     *     case_id: string, type: string, model: string, answer: ?string, understood: ?string, error: ?string,
     *     cost_usd: ?string, latency_ms: int, input_tokens: int, output_tokens: int, cached_tokens: int,
     *     thinking_tokens: int, calls: list<array<string, mixed>>
     * }
     */
    public function run(array $prompts, array $case, string $model): array
    {
        $calls = [];
        $answer = null;
        $understood = null;
        $error = null;
        $history = $case['history'] ?? [];

        try {
            $customerText = (string) ($case['text'] ?? '');

            if ($case['type'] === 'voice') {
                $response = $this->call($calls, 'transcription', $model, $prompts['transcription'],
                    InboundMediaPrompts::TRANSCRIPTION_USER_MESSAGE, ['attachments' => [$this->attachment('audio', $case)]]);
                $understood = InboundMediaPrompts::parseTranscript($response->text);
                if ($understood === null) {
                    throw new AiGatewayException('Voice message was not understood.', AiRequestOutcome::InvalidResponse);
                }
                $customerText = $understood;
            }

            if ($case['type'] === 'image') {
                $caption = $case['caption'] ?? null;
                $response = $this->call($calls, 'vision', $model, $prompts['vision'],
                    InboundMediaPrompts::visionUserMessage($caption), ['attachments' => [$this->attachment('image', $case)]]);
                $understood = trim($response->text);
                $customerText = InboundMediaPrompts::imageCustomerText($caption, $understood);
            }

            $response = $this->call($calls, 'sales_reply', $model, $prompts['sales'], $customerText, ['history' => $history]);
            $answer = $this->faqLearning->parseKnowledgeGapMarker($response->text)['reply'];

            try {
                $this->call($calls, 'order_extraction', $model, $prompts['extraction'],
                    $this->orderPipeline->buildExtractionUserMessage($customerText, $answer), [
                        'history' => $history,
                        'timeout' => max(1, (int) config('ai.gemini.extraction_timeout', 8)),
                    ]);
            } catch (AiGatewayException) {
                // Live replies also survive a failed extraction; the call row keeps the error.
            }
        } catch (AiGatewayException $e) {
            $error = $e->getMessage();
        }

        return [
            'case_id' => (string) $case['id'],
            'type' => (string) $case['type'],
            'model' => $model,
            'answer' => $answer,
            'understood' => $understood,
            'error' => $error,
            'cost_usd' => $this->totalCost($calls),
            'latency_ms' => array_sum(array_column($calls, 'latency_ms')),
            'input_tokens' => array_sum(array_column($calls, 'input_tokens')),
            'output_tokens' => array_sum(array_column($calls, 'output_tokens')),
            'cached_tokens' => array_sum(array_column($calls, 'cached_tokens')),
            'thinking_tokens' => array_sum(array_column($calls, 'thinking_tokens')),
            'calls' => $calls,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $calls
     * @param  array<string, mixed>  $options
     */
    private function call(
        array &$calls,
        string $purpose,
        string $model,
        string $systemPrompt,
        string $userMessage,
        array $options,
    ): AiProviderResponse {
        $sentAudio = ($options['attachments'][0]['type'] ?? null) === 'audio';

        for ($attempt = 0; ; $attempt++) {
            $startedAt = hrtime(true);

            try {
                $response = $this->provider->complete($systemPrompt, $userMessage, $options + ['model' => $model]);
                $calls[] = $this->callRow($purpose, $model, $response->model, $response->usage, $startedAt, $sentAudio, null);

                return $response;
            } catch (AiGatewayException $e) {
                // Waiting for quota is not model latency, so rate-limited tries are not recorded.
                if ($e->outcome === AiRequestOutcome::RateLimited && $attempt < self::MAX_RATE_LIMIT_RETRIES) {
                    Sleep::for(min(60, max(1, $e->retryAfterSeconds ?? 10 * ($attempt + 1))))->seconds();

                    continue;
                }

                $calls[] = $this->callRow(
                    $purpose, $model, $e->model, $e->usage ?? AiTokenUsage::unavailable(), $startedAt, $sentAudio, $e->outcome->value,
                );

                throw $e;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function callRow(
        string $purpose,
        string $model,
        ?string $servedModel,
        AiTokenUsage $usage,
        int $startedAt,
        bool $sentAudio,
        ?string $error,
    ): array {
        return [
            'purpose' => $purpose,
            // Google can reroute retired model names, so price what actually answered.
            'served_model' => $servedModel ?? $model,
            'latency_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'input_tokens' => $usage->inputTokens ?? 0,
            'output_tokens' => $usage->outputTokens ?? 0,
            'cached_tokens' => $usage->cachedInputTokens ?? 0,
            'thinking_tokens' => $usage->thinkingTokens ?? 0,
            'cost_usd' => $this->costs->costUsd($servedModel ?? $model, $usage, $sentAudio),
            'error' => $error,
        ];
    }

    /**
     * Unknown when any call has an unknown cost, so averages are never understated.
     *
     * @param  list<array<string, mixed>>  $calls
     */
    private function totalCost(array $calls): ?string
    {
        $total = BigDecimal::zero()->toScale(AiCostCalculator::SCALE);

        foreach ($calls as $call) {
            if ($call['cost_usd'] === null) {
                return null;
            }
            $total = $total->plus($call['cost_usd']);
        }

        return $calls === [] ? null : (string) $total;
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array{type: string, mime_type: string, base64: string}
     */
    private function attachment(string $type, array $case): array
    {
        return [
            'type' => $type,
            'mime_type' => (string) $case['media_mime'],
            'base64' => base64_encode((string) file_get_contents((string) $case['media_file'])),
        ];
    }
}
