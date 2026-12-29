<?php

namespace App\Domain\Delivery\Exceptions;

use RuntimeException;

class DeliveryOutcomeException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
