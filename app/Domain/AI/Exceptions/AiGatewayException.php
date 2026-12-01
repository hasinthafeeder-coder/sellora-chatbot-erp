<?php

namespace App\Domain\AI\Exceptions;

use App\Domain\AI\Enums\AiRequestOutcome;
use RuntimeException;
use Throwable;

/**
 * Normalized AI gateway / provider failure.
 *
 * Messages must never include API keys, raw prompts, or full response bodies.
 */
class AiGatewayException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly AiRequestOutcome $outcome,
        public readonly bool $retryable = false,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly string $provider = 'unknown',
        public readonly ?string $model = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
