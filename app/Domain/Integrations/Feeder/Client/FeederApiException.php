<?php

namespace App\Domain\Integrations\Feeder\Client;

use RuntimeException;
use Throwable;

/**
 * Feeder Integration API failure. Never carries secrets or grant tokens.
 */
final class FeederApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = 'INTERNAL_ERROR',
        public readonly int $httpStatus = 0,
        public readonly array $details = [],
        public readonly bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
