<?php

namespace App\Domain\AI\Providers;

use App\Domain\AI\Contracts\AIProviderInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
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
     * @param  array<string, mixed>  $options
     */
    public function generate(string $systemPrompt, string $userMessage, array $options = []): string
    {
        $apiKey = $this->apiKey ?? config('ai.gemini.api_key');

        if (blank($apiKey)) {
            throw new RuntimeException(
                'Gemini API key is not configured. Set GEMINI_API_KEY in the environment.'
            );
        }

        $model = $options['model'] ?? $this->model ?? config('ai.gemini.model');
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
            $response = $this->client((string) $apiKey)
                ->post("{$baseUrl}/interactions", $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException(
                'Gemini API network/timeout error: '.$this->safeExceptionMessage($e),
                previous: $e
            );
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Gemini API request failed: '.$this->safeExceptionMessage($e),
                previous: $e
            );
        }

        if ($response->failed()) {
            throw $this->httpFailureException($response, (string) $model, $baseUrl);
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new RuntimeException(
                'Gemini Interactions API returned a malformed response (expected JSON object).'
            );
        }

        $status = $json['status'] ?? null;
        if (is_string($status) && $status !== '' && ! in_array($status, ['completed', 'ok'], true)) {
            throw new RuntimeException(
                "Gemini Interactions API interaction did not complete (status: {$status})."
            );
        }

        return $this->extractAssistantText($json);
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

        $input[] = [
            'type' => 'user_input',
            'content' => [
                ['type' => 'text', 'text' => $userMessage],
            ],
        ];

        return $input;
    }

    /**
     * Extract assistant text from an Interactions API response.
     *
     * Walks `steps` for `model_output` text blocks. Prefers the trailing
     * consecutive text content (SDK `output_text` behaviour) rather than
     * assuming the first field is always the final answer.
     *
     * @param  array<string, mixed>  $payload
     */
    private function extractAssistantText(array $payload): string
    {
        $steps = $payload['steps'] ?? null;

        if (! is_array($steps)) {
            throw new RuntimeException(
                'Gemini Interactions API returned a malformed response (missing steps array).'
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
            // Fallback: some responses may expose a convenience field.
            $fallback = $payload['output_text'] ?? null;
            if (is_string($fallback) && trim($fallback) !== '') {
                return $fallback;
            }

            throw new RuntimeException(
                'Gemini Interactions API returned no usable assistant text in model_output steps.'
            );
        }

        // Mirror SDK output_text: join consecutive text blocks from the last model_output group.
        $lastGroup = $modelOutputTextGroups[array_key_last($modelOutputTextGroups)];
        $text = trim(implode('', $lastGroup));

        if ($text === '') {
            throw new RuntimeException(
                'Gemini Interactions API returned an empty assistant text response.'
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

            // Accept explicit text blocks; also accept text-bearing blocks without type.
            if ($type === null || $type === 'text') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    private function httpFailureException(Response $response, string $model, string $baseUrl): RuntimeException
    {
        $status = $response->status();
        $apiMessage = $this->extractApiErrorMessage($response);

        $detail = $apiMessage !== null ? " {$apiMessage}" : '';

        $message = match (true) {
            $status === 400 => "Gemini API bad request (HTTP 400).{$detail}",
            $status === 401, $status === 403 => "Gemini API authentication/authorization failed (HTTP {$status}). Check GEMINI_API_KEY.{$detail}",
            $status === 404 => "Gemini model or Interactions API endpoint is unavailable (HTTP 404). Configured model [{$model}] via [{$baseUrl}/interactions].{$detail}",
            $status === 429 => "Gemini API rate limit exceeded (HTTP 429).{$detail}",
            $status >= 500 => "Gemini API server error (HTTP {$status}).{$detail}",
            default => "Gemini API request failed (HTTP {$status}).{$detail}",
        };

        return new RuntimeException($this->redactSecrets($message));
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

        // Keep diagnostics short; never echo huge payloads or secrets.
        $snippet = mb_substr($this->redactSecrets($body), 0, 300);

        return $snippet;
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

    private function client(string $apiKey): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->timeout((int) config('ai.gemini.timeout', 30))
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
            ]);
    }
}
