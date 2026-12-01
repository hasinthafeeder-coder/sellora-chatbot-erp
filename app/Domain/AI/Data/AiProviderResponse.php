<?php

namespace App\Domain\AI\Data;

/**
 * Normalized successful provider completion (text + optional usage/model).
 */
final class AiProviderResponse
{
    public readonly AiTokenUsage $usage;

    public function __construct(
        public readonly string $text,
        public readonly string $provider,
        public readonly ?string $model = null,
        ?AiTokenUsage $usage = null,
        public readonly ?string $providerRequestId = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        $this->usage = $usage ?? AiTokenUsage::unavailable();
    }

    /**
     * @return array<string, mixed>
     */
    public function usageMetadata(): array
    {
        return $this->usage->toArray();
    }
}
