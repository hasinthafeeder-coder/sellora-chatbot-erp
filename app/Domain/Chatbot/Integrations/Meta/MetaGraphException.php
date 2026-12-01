<?php

namespace App\Domain\Chatbot\Integrations\Meta;

use RuntimeException;
use Throwable;

/**
 * Graph API failure with safe, redacted messaging for callers.
 *
 * Never include access tokens or app secrets in the exception message.
 */
class MetaGraphException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?int $httpStatus = null,
        public readonly ?int $providerErrorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
