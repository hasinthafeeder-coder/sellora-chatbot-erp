<?php

namespace App\Domain\Media\Exceptions;

use RuntimeException;
use Throwable;

class MediaException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reasonCode,
        public readonly bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function unsupportedMime(string $mime): self
    {
        return new self(
            'Unsupported media type.',
            reasonCode: 'unsupported_mime',
            retryable: false,
        );
    }

    public static function oversized(int $maxBytes): self
    {
        return new self(
            'Media exceeds the configured size limit.',
            reasonCode: 'oversized',
            retryable: false,
        );
    }

    public static function unavailable(string $detail = 'Media is unavailable.'): self
    {
        return new self(
            $detail,
            reasonCode: 'unavailable',
            retryable: true,
        );
    }

    public static function expired(): self
    {
        return new self(
            'Provider media is no longer available.',
            reasonCode: 'expired',
            retryable: false,
        );
    }

    public static function malformed(): self
    {
        return new self(
            'Media content failed validation.',
            reasonCode: 'malformed',
            retryable: false,
        );
    }

    public static function unauthorized(): self
    {
        return new self(
            'Media download is not authorized for this connection.',
            reasonCode: 'unauthorized',
            retryable: false,
        );
    }
}
