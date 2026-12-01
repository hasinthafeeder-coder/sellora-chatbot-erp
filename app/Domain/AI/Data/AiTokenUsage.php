<?php

namespace App\Domain\AI\Data;

use App\Domain\AI\Enums\AiTokenUsageSource;

/**
 * Token usage for operational cost analysis only — not a tenant billing charge.
 */
final class AiTokenUsage
{
    public function __construct(
        public readonly AiTokenUsageSource $source,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $totalTokens = null,
    ) {}

    public static function unavailable(): self
    {
        return new self(AiTokenUsageSource::Unavailable);
    }

    /**
     * @param  array{input?: int|null, output?: int|null, total?: int|null}  $counts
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
     *     total_tokens: int|null
     * }
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source->value,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'total_tokens' => $this->totalTokens,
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
