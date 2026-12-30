<?php

namespace App\Domain\AI\Data;

use App\Domain\AI\Enums\AiTokenUsageSource;

/**
 * Token usage for operational cost analysis only — not a tenant billing charge.
 *
 * inputTokens includes cached and audio tokens. outputTokens excludes thinking tokens.
 */
final class AiTokenUsage
{
    public function __construct(
        public readonly AiTokenUsageSource $source,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $totalTokens = null,
        public readonly ?int $cachedInputTokens = null,
        public readonly ?int $thinkingTokens = null,
        public readonly ?int $audioInputTokens = null,
        public readonly ?int $cachedAudioInputTokens = null,
    ) {}

    public static function unavailable(): self
    {
        return new self(AiTokenUsageSource::Unavailable);
    }

    /**
     * @param  array{input?: mixed, output?: mixed, total?: mixed, cached?: mixed, thinking?: mixed, audio?: mixed, cached_audio?: mixed}  $counts
     */
    public static function providerReported(array $counts): self
    {
        $input = self::nonNegativeIntOrNull($counts['input'] ?? null);
        $output = self::nonNegativeIntOrNull($counts['output'] ?? null);
        $total = self::nonNegativeIntOrNull($counts['total'] ?? null);

        if ($input === null && $output === null && $total === null) {
            return self::unavailable();
        }

        return new self(
            AiTokenUsageSource::ProviderReported,
            inputTokens: $input,
            outputTokens: $output,
            totalTokens: $total,
            cachedInputTokens: self::nonNegativeIntOrNull($counts['cached'] ?? null),
            thinkingTokens: self::nonNegativeIntOrNull($counts['thinking'] ?? null),
            audioInputTokens: self::nonNegativeIntOrNull($counts['audio'] ?? null),
            cachedAudioInputTokens: self::nonNegativeIntOrNull($counts['cached_audio'] ?? null),
        );
    }

    public function isProviderReported(): bool
    {
        return $this->source === AiTokenUsageSource::ProviderReported;
    }

    /**
     * Safe metadata shape for message attribution / logs (no secrets).
     *
     * @return array{
     *     source: string,
     *     input_tokens: int|null,
     *     output_tokens: int|null,
     *     total_tokens: int|null,
     *     cached_input_tokens: int|null,
     *     thinking_tokens: int|null,
     *     audio_input_tokens: int|null
     * }
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source->value,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
            'cached_input_tokens' => $this->cachedInputTokens,
            'thinking_tokens' => $this->thinkingTokens,
            'audio_input_tokens' => $this->audioInputTokens,
        ];
    }

    private static function nonNegativeIntOrNull(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return null;
        }

        $int = (int) $value;

        return $int >= 0 ? $int : null;
    }
}
