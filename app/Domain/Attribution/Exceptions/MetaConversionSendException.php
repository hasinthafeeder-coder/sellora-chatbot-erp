<?php

namespace App\Domain\Attribution\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Classified Conversions API failure. Messages are redacted: no tokens,
 * click ids or customer data.
 */
class MetaConversionSendException extends RuntimeException
{
    public const RETRYABLE = 'retryable';

    public const PERMANENT = 'permanent';

    /** The request may have reached Meta; resending could double-count. */
    public const AMBIGUOUS = 'ambiguous';

    public function __construct(
        string $message,
        public readonly string $classification,
        public readonly string $errorCode,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return $this->classification === self::RETRYABLE;
    }

    public function isAmbiguous(): bool
    {
        return $this->classification === self::AMBIGUOUS;
    }

    public function isCredentialProblem(): bool
    {
        return in_array($this->errorCode, ['invalid_token', 'permission_denied'], true);
    }
}
