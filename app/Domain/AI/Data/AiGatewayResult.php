<?php

namespace App\Domain\AI\Data;

use App\Domain\AI\Enums\AiRequestOutcome;

/**
 * Gateway result for a completed (successful) AI request attempt chain.
 */
final class AiGatewayResult
{
    public function __construct(
        public readonly string $text,
        public readonly string $provider,
        public readonly ?string $model,
        public readonly AiTokenUsage $usage,
        public readonly AiRequestOutcome $outcome,
        public readonly string $requestId,
        public readonly int $attemptCount,
        public readonly int $durationMs,
        public readonly ?string $providerRequestId = null,
    ) {}

    /**
     * Attribution payload safe for message metadata (no prompts/credentials).
     *
     * @return array<string, mixed>
     */
    public function attribution(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'request_id' => $this->requestId,
            'outcome' => $this->outcome->value,
            'provider_usage' => $this->usage->toArray(),
            'attempt_count' => $this->attemptCount,
            'duration_ms' => $this->durationMs,
            'provider_request_id' => $this->providerRequestId,
            'error_class' => null,
        ];
    }
}
