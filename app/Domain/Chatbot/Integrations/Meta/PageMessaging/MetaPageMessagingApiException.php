<?php

namespace App\Domain\Chatbot\Integrations\Meta\PageMessaging;

use RuntimeException;
use Throwable;

class MetaPageMessagingApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly array $payload = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
