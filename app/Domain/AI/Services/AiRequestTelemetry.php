<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Data\AiGatewayResult;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Models\AiRequestEvent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lightweight structured AI request observability.
 *
 * Never logs API keys, prompts, customer message bodies, or full provider payloads.
 * Persists one durable ai_request_events row per finalized generate() call for analytics.
 * Telemetry failures must not break the customer reply path.
 */
class AiRequestTelemetry
{
    public function __construct(
        private readonly AiCostCalculator $costs = new AiCostCalculator,
    ) {}

    /**
     * @param  array<string, mixed>  $extra
     */
    public function recordSuccess(AiGatewayRequest $request, AiGatewayResult $result, array $extra = []): void
    {
        $costFields = $this->costFields($request, $result->model, $result->usage);
        $context = array_merge([
            'event' => 'ai_gateway_request',
            'outcome' => $result->outcome->value,
            'provider' => $result->provider,
            'model' => $result->model,
            'request_id' => $result->requestId,
            'provider_request_id' => $result->providerRequestId,
            'attempt_count' => $result->attemptCount,
            'duration_ms' => $result->durationMs,
            'business_id' => $request->businessId,
            'conversation_id' => $request->conversationId,
            'token_usage_source' => $result->usage->source->value,
            'input_tokens' => $result->usage->inputTokens,
            'output_tokens' => $result->usage->outputTokens,
            'total_tokens' => $result->usage->totalTokens,
        ], $costFields, $extra);

        $this->safeLog('info', 'ai.gateway.request', $context);
        $this->safePersist([
            'business_id' => $request->businessId,
            'conversation_id' => $request->conversationId,
            'request_id' => $result->requestId,
            'outcome' => $result->outcome->value,
            'provider' => $result->provider !== '' ? $result->provider : 'unknown',
            'model' => $result->model,
            'attempt_count' => max(1, $result->attemptCount),
            'duration_ms' => max(0, $result->durationMs),
            'retryable' => null,
            'http_status' => null,
            'token_usage_source' => $result->usage->source->value,
            'input_tokens' => $result->usage->inputTokens,
            'output_tokens' => $result->usage->outputTokens,
            'total_tokens' => $result->usage->totalTokens,
            ...$costFields,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function recordFailure(
        AiGatewayRequest $request,
        AiRequestOutcome $outcome,
        string $provider,
        ?string $model,
        string $requestId,
        int $attemptCount,
        int $durationMs,
        ?AiGatewayException $exception = null,
        array $extra = [],
    ): void {
        $usage = $exception?->usage ?? AiTokenUsage::unavailable();
        $costFields = $this->costFields($request, $model, $usage);
        $context = array_merge([
            'event' => 'ai_gateway_request',
            'outcome' => $outcome->value,
            'provider' => $provider,
            'model' => $model,
            'request_id' => $requestId,
            'attempt_count' => $attemptCount,
            'duration_ms' => $durationMs,
            'business_id' => $request->businessId,
            'conversation_id' => $request->conversationId,
            'retryable' => $exception?->isRetryable(),
            'http_status' => $exception?->httpStatus,
            'error_class' => $exception !== null ? class_basename($exception) : null,
            // Safe short message only — never log credentials/prompts.
            'error_code' => $exception !== null
                ? mb_substr($this->redact($exception->getMessage()), 0, 180)
                : null,
            'token_usage_source' => $usage->source->value,
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'total_tokens' => $usage->totalTokens,
        ], $costFields, $extra);

        $this->safeLog('warning', 'ai.gateway.request', $context);
        $this->safePersist([
            'business_id' => $request->businessId,
            'conversation_id' => $request->conversationId,
            'request_id' => $requestId,
            'outcome' => $outcome->value,
            'provider' => $provider !== '' ? $provider : 'unknown',
            'model' => $model,
            'attempt_count' => max(1, $attemptCount),
            'duration_ms' => max(0, $durationMs),
            'retryable' => $exception?->isRetryable(),
            'http_status' => $exception?->httpStatus,
            'token_usage_source' => $usage->source->value,
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'total_tokens' => $usage->totalTokens,
            ...$costFields,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function costFields(AiGatewayRequest $request, ?string $model, AiTokenUsage $usage): array
    {
        $cost = null;

        try {
            $attachments = (array) ($request->options['attachments'] ?? []);
            $sentAudio = in_array('audio', array_column($attachments, 'type'), true);
            $cost = $this->costs->costUsd($model, $usage, $sentAudio);
        } catch (Throwable) {
            // A bad price entry must never break the reply path; cost stays unknown.
        }

        return [
            'reply_key' => $request->replyKey,
            'purpose' => $request->purpose,
            'cached_input_tokens' => $usage->cachedInputTokens,
            'audio_input_tokens' => $usage->audioInputTokens,
            'thinking_tokens' => $usage->thinkingTokens,
            'cost_usd' => $cost,
            'price_version' => $cost !== null ? $this->costs->priceVersion() : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function safePersist(array $attributes): void
    {
        try {
            AiRequestEvent::query()->create($attributes);
        } catch (Throwable) {
            // Durable telemetry must never break AI or customer paths.
        }
    }

    private function redact(string $value): string
    {
        $value = preg_replace('/([?&]key=)[^&\s]+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/\b(key=)[^\s,"\']+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(AQ\.[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;
        $value = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[REDACTED]', $value) ?? $value;

        return $value;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function safeLog(string $level, string $message, array $context): void
    {
        try {
            Log::log($level, $message, $this->scrub($context));
        } catch (Throwable) {
            // Telemetry must never break AI or customer paths.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function scrub(array $context): array
    {
        $blocked = [
            'api_key', 'access_token', 'authorization', 'system_prompt',
            'user_message', 'prompt', 'payload', 'response_body', 'raw',
        ];

        foreach ($blocked as $key) {
            unset($context[$key]);
        }

        return $context;
    }
}
