<?php

namespace App\Domain\AI\Providers;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Support\AiRequestTimeBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Gemini Interactions API adapter.
 *
 * Credentials come only from configuration / environment.
 * This class must not invent business data — it only transports prompts
 * and returns model text for application-layer validation.
 *
 * Conversation history remains application-controlled (stateless Interactions
 * requests with store=false). Sellora's messages table is the source of truth.
 */
class GeminiProvider implements AIProviderInterface
{
    public function __construct(
        private readonly ?string $apiKey = null,
        private readonly ?string $model = null,
        private readonly ?string $baseUrl = null,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    /**
     * Gemini Interactions API can accept inline image parts when vision is enabled.
     */
    public function supportsVision(): bool
    {
        return (bool) config('ai.vision_enabled', true);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function generate(string $systemPrompt, string $userMessage, array $options = []): string
    {
        return $this->complete($systemPrompt, $userMessage, $options)->text;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function complete(string $systemPrompt, string $userMessage, array $options = []): AiProviderResponse
    {
        $apiKey = $this->apiKey ?? config('ai.gemini.api_key');

        if (blank($apiKey)) {
            throw new AiGatewayException(
                message: 'Gemini API key is not configured. Set GEMINI_API_KEY in the environment.',
                outcome: AiRequestOutcome::Configuration,
                retryable: false,
                provider: $this->name(),
                model: $this->resolveModel($options),
            );
        }

        $model = $this->resolveModel($options);
        $baseUrl = rtrim(
            $this->baseUrl ?? (string) config('ai.gemini.base_url'),
            '/'
        );

        $payload = [
            'model' => $model,
            'system_instruction' => $systemPrompt,
            'input' => $this->buildInput($userMessage, $options),
            // Keep history under Sellora control; do not rely on Gemini server state.
            'store' => false,
            'generation_config' => [
                'temperature' => $options['temperature'] ?? config('ai.gemini.temperature'),
                'max_output_tokens' => $options['max_output_tokens'] ?? config('ai.gemini.max_output_tokens'),
            ],
        ];

        try {
            $response = $this->client((string) $apiKey, $options)
                ->post("{$baseUrl}/interactions", $payload);
        } catch (ConnectionException $e) {
            $message = $this->safeExceptionMessage($e);
            $isTimeout = str_contains(strtolower($message), 'timed out')
                || str_contains(strtolower($message), 'timeout');

            throw new AiGatewayException(
                message: $isTimeout
                    ? 'Gemini API network/timeout error: '.$message
                    : 'Gemini API connection error: '.$message,
                outcome: $isTimeout ? AiRequestOutcome::Timeout : AiRequestOutcome::ConnectionError,
                retryable: true,
                provider: $this->name(),
                model: $model,
                previous: $e,
            );
        } catch (AiGatewayException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AiGatewayException(
                message: 'Gemini API request failed: '.$this->safeExceptionMessage($e),
                outcome: AiRequestOutcome::ProviderError,
                retryable: false,
                provider: $this->name(),
                model: $model,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->httpFailureException($response, (string) $model, $baseUrl);
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new AiGatewayException(
                message: 'Gemini Interactions API returned a malformed response (expected JSON object).',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                httpStatus: $response->status(),
                provider: $this->name(),
                model: $model,
            );
        }

        // Read usage first: incomplete or empty answers are still billed.
        $usage = $this->extractTokenUsage($json);
        $status = $json['status'] ?? null;
        if (is_string($status) && $status !== '' && ! in_array($status, ['completed', 'ok'], true)) {
            throw new AiGatewayException(
                message: "Gemini Interactions API interaction did not complete (status: {$status}).",
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                httpStatus: $response->status(),
                provider: $this->name(),
                model: $model,
                usage: $usage,
            );
        }

        $text = $this->extractAssistantText($json, $model, $usage);
        $providerRequestId = $this->extractProviderRequestId($json);
        $resolvedModel = is_string($json['model'] ?? null) && $json['model'] !== ''
            ? (string) $json['model']
            : $model;

        return new AiProviderResponse(
            text: $text,
            provider: $this->name(),
            model: $resolvedModel,
            usage: $usage,
            providerRequestId: $providerRequestId,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveModel(array $options): string
    {
        return (string) ($options['model'] ?? $this->model ?? config('ai.gemini.model'));
    }

    /**
     * Build Interactions API input steps from application history + current message.
     *
     * @param  array<string, mixed>  $options
     * @return list<array{type: string, content: list<array{type: string, text: string}>}>
     */
    private function buildInput(string $userMessage, array $options): array
    {
        $input = [];

        $history = $options['history'] ?? [];
        if (is_array($history)) {
            foreach ($history as $turn) {
                if (! is_array($turn)) {
                    continue;
                }

                $role = $turn['role'] ?? null;
                $text = $turn['text'] ?? null;

                if (! is_string($role) || ! is_string($text) || $text === '') {
                    continue;
                }

                $type = match ($role) {
                    'user' => 'user_input',
                    'model' => 'model_output',
                    default => null,
                };

                if ($type === null) {
                    continue;
                }

                $input[] = [
                    'type' => $type,
                    'content' => [
                        ['type' => 'text', 'text' => $text],
                    ],
                ];
            }
        }

        $content = [
            ['type' => 'text', 'text' => $userMessage],
        ];

        $attachments = $options['attachments'] ?? [];
        if (is_array($attachments)) {
            foreach ($attachments as $attachment) {
                if (! is_array($attachment)) {
                    continue;
                }

                $type = (string) ($attachment['type'] ?? '');
                $mime = strtolower((string) ($attachment['mime_type'] ?? ''));
                $base64 = (string) ($attachment['base64'] ?? '');

                $allowed = match ($type) {
                    'image' => $this->supportsVision()
                        && in_array($mime, (array) config('sellora.media.inbound_image_mimes', []), true),
                    'audio' => str_starts_with($mime, 'audio/'),
                    default => false,
                };

                if (! $allowed || $base64 === '') {
                    continue;
                }

                // Gemini Interactions inline media part (no remote URL fetching).
                $content[] = [
                    'type' => $type,
                    'mime_type' => $mime,
                    'data' => $base64,
                ];
            }
        }

        $input[] = [
            'type' => 'user_input',
            'content' => $content,
        ];

        return $input;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractAssistantText(array $payload, string $model, AiTokenUsage $usage): string
    {
        $steps = $payload['steps'] ?? null;

        if (! is_array($steps)) {
            throw new AiGatewayException(
                message: 'Gemini Interactions API returned a malformed response (missing steps array).',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                provider: $this->name(),
                model: $model,
                usage: $usage,
            );
        }

        /** @var list<list<string>> $modelOutputTextGroups */
        $modelOutputTextGroups = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            if (($step['type'] ?? null) !== 'model_output') {
                continue;
            }

            $texts = $this->extractTextBlocks($step['content'] ?? null);

            if ($texts !== []) {
                $modelOutputTextGroups[] = $texts;
            }
        }

        if ($modelOutputTextGroups === []) {
            $fallback = $payload['output_text'] ?? null;
            if (is_string($fallback) && trim($fallback) !== '') {
                return $fallback;
            }

            throw new AiGatewayException(
                message: 'Gemini Interactions API returned no usable assistant text in model_output steps.',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                provider: $this->name(),
                model: $model,
                usage: $usage,
            );
        }

        $lastGroup = $modelOutputTextGroups[array_key_last($modelOutputTextGroups)];
        $text = trim(implode('', $lastGroup));

        if ($text === '') {
            throw new AiGatewayException(
                message: 'Gemini Interactions API returned an empty assistant text response.',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                provider: $this->name(),
                model: $model,
                usage: $usage,
            );
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function extractTextBlocks(mixed $content): array
    {
        if (is_string($content)) {
            return $content === '' ? [] : [$content];
        }

        if (! is_array($content)) {
            return [];
        }

        $texts = [];

        foreach ($content as $block) {
            if (is_string($block) && $block !== '') {
                $texts[] = $block;

                continue;
            }

            if (! is_array($block)) {
                continue;
            }

            $type = $block['type'] ?? null;
            $text = $block['text'] ?? null;

            if (! is_string($text) || $text === '') {
                continue;
            }

            if ($type === null || $type === 'text') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Extract provider-reported token usage only. Never invent counts.
     *
     * Supports Interactions-style `usage` and generateContent-style `usageMetadata`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function extractTokenUsage(array $payload): AiTokenUsage
    {
        $usage = $payload['usage'] ?? null;
        if (is_array($usage)) {
            // Interactions API reports total_input_tokens / total_output_tokens;
            // keep legacy aliases for generateContent-style payloads and fixtures.
            $reported = AiTokenUsage::providerReported([
                'input' => $usage['total_input_tokens']
                    ?? $usage['input_tokens']
                    ?? $usage['prompt_tokens']
                    ?? $usage['promptTokenCount']
                    ?? null,
                'output' => $usage['total_output_tokens']
                    ?? $usage['output_tokens']
                    ?? $usage['completion_tokens']
                    ?? $usage['candidatesTokenCount']
                    ?? null,
                'total' => $usage['total_tokens'] ?? $usage['totalTokenCount'] ?? null,
                'cached' => $usage['total_cached_tokens'] ?? $usage['cachedContentTokenCount'] ?? null,
                'thinking' => $usage['total_thought_tokens'] ?? $usage['thoughtsTokenCount'] ?? null,
                'audio' => $this->audioTokens($usage['input_tokens_by_modality'] ?? null, 'tokens'),
                'cached_audio' => $this->audioTokens($usage['cached_tokens_by_modality'] ?? null, 'tokens'),
            ]);

            if ($reported->isProviderReported()) {
                return $reported;
            }
        }

        $meta = $payload['usageMetadata'] ?? $payload['usage_metadata'] ?? null;
        if (is_array($meta)) {
            return AiTokenUsage::providerReported([
                'input' => $meta['promptTokenCount'] ?? $meta['prompt_token_count'] ?? $meta['input_tokens'] ?? null,
                'output' => $meta['candidatesTokenCount'] ?? $meta['candidates_token_count'] ?? $meta['output_tokens'] ?? null,
                'total' => $meta['totalTokenCount'] ?? $meta['total_token_count'] ?? $meta['total_tokens'] ?? null,
                'cached' => $meta['cachedContentTokenCount'] ?? $meta['cached_content_token_count'] ?? null,
                'thinking' => $meta['thoughtsTokenCount'] ?? $meta['thoughts_token_count'] ?? null,
                'audio' => $this->audioTokens($meta['promptTokensDetails'] ?? null, 'tokenCount'),
                'cached_audio' => $this->audioTokens($meta['cacheTokensDetails'] ?? null, 'tokenCount'),
            ]);
        }

        return AiTokenUsage::unavailable();
    }

    /**
     * Audio share of a per-modality token breakdown, or null when no breakdown was reported.
     */
    private function audioTokens(mixed $breakdown, string $countKey): ?int
    {
        if (! is_array($breakdown) || $breakdown === []) {
            return null;
        }

        $tokens = 0;
        foreach ($breakdown as $entry) {
            if (is_array($entry) && strtolower((string) ($entry['modality'] ?? '')) === 'audio') {
                $tokens += (int) ($entry[$countKey] ?? 0);
            }
        }

        return $tokens;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractProviderRequestId(array $payload): ?string
    {
        foreach (['id', 'interaction_id', 'response_id'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function httpFailureException(Response $response, string $model, string $baseUrl): AiGatewayException
    {
        $status = $response->status();
        $apiMessage = $this->extractApiErrorMessage($response);
        $detail = $apiMessage !== null ? " {$apiMessage}" : '';
        $retryAfter = $this->parseRetryAfter($response);

        return match (true) {
            $status === 400 => new AiGatewayException(
                message: $this->redactSecrets("Gemini API bad request (HTTP 400).{$detail}"),
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                httpStatus: $status,
                provider: $this->name(),
                model: $model,
            ),
            $status === 401, $status === 403 => new AiGatewayException(
                message: $this->redactSecrets(
                    "Gemini API authentication/authorization failed (HTTP {$status}). Check GEMINI_API_KEY.{$detail}"
                ),
                outcome: AiRequestOutcome::Authentication,
                retryable: false,
                httpStatus: $status,
                provider: $this->name(),
                model: $model,
            ),
            $status === 404 => new AiGatewayException(
                message: $this->redactSecrets(
                    "Gemini model or Interactions API endpoint is unavailable (HTTP 404). Configured model [{$model}] via [{$baseUrl}/interactions].{$detail}"
                ),
                outcome: AiRequestOutcome::Configuration,
                retryable: false,
                httpStatus: $status,
                provider: $this->name(),
                model: $model,
            ),
            $status === 429 => new AiGatewayException(
                message: $this->redactSecrets("Gemini API rate limit exceeded (HTTP 429).{$detail}"),
                outcome: AiRequestOutcome::RateLimited,
                retryable: true,
                httpStatus: $status,
                retryAfterSeconds: $retryAfter,
                provider: $this->name(),
                model: $model,
            ),
            $status >= 500 => new AiGatewayException(
                message: $this->redactSecrets("Gemini API server error (HTTP {$status}).{$detail}"),
                outcome: AiRequestOutcome::ProviderError,
                retryable: true,
                httpStatus: $status,
                retryAfterSeconds: $retryAfter,
                provider: $this->name(),
                model: $model,
            ),
            default => new AiGatewayException(
                message: $this->redactSecrets("Gemini API request failed (HTTP {$status}).{$detail}"),
                outcome: AiRequestOutcome::ProviderError,
                retryable: false,
                httpStatus: $status,
                provider: $this->name(),
                model: $model,
            ),
        };
    }

    private function parseRetryAfter(Response $response): ?int
    {
        $header = $response->header('Retry-After');
        if (! is_string($header) || trim($header) === '') {
            return null;
        }

        $header = trim($header);
        if (ctype_digit($header)) {
            return max(0, (int) $header);
        }

        $when = strtotime($header);
        if ($when === false) {
            return null;
        }

        return max(0, $when - time());
    }

    private function extractApiErrorMessage(Response $response): ?string
    {
        $json = $response->json();

        if (is_array($json)) {
            $message = data_get($json, 'error.message');
            if (is_string($message) && $message !== '') {
                return $this->redactSecrets($message);
            }
        }

        $body = trim($response->body());

        if ($body === '') {
            return null;
        }

        return mb_substr($this->redactSecrets($body), 0, 300);
    }

    private function safeExceptionMessage(Throwable $e): string
    {
        return $this->redactSecrets($e->getMessage());
    }

    private function redactSecrets(string $value): string
    {
        $value = preg_replace('/([?&]key=)[^&\s]+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/\b(key=)[^\s,"\']+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(x-goog-api-key["\']?\s*[:=]\s*)[^\s,"\']+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(AQ\.[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;

        return $value;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function client(string $apiKey, array $options = []): PendingRequest
    {
        $configuredTimeout = max(1, (int) ($options['timeout'] ?? config('ai.gemini.timeout', 20)));
        $configuredConnect = max(1, (int) ($options['connect_timeout'] ?? config('ai.gemini.connect_timeout', 5)));

        // Cap under remaining PHP execution time so ConnectionException wins over FatalError.
        $timeout = AiRequestTimeBudget::capTimeoutSeconds($configuredTimeout, bufferSeconds: 2);
        $connectTimeout = min($configuredConnect, $timeout);

        return Http::acceptJson()
            ->asJson()
            ->timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
            ]);
    }
}
