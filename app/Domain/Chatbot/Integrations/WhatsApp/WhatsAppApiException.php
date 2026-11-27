<?php

namespace App\Domain\Chatbot\Integrations\WhatsApp;

use RuntimeException;
use Throwable;

class WhatsAppApiException extends RuntimeException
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
