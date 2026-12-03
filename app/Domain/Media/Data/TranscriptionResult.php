<?php

namespace App\Domain\Media\Data;

final class TranscriptionResult
{
    public function __construct(
        public readonly bool $success,
        public readonly string $text,
        public readonly string $provider,
        public readonly ?string $language = null,
        public readonly ?float $confidence = null,
        public readonly ?string $failureReason = null,
    ) {}

    public static function failed(string $provider, string $reason): self
    {
        return new self(
            success: false,
            text: '',
            provider: $provider,
            failureReason: $reason,
        );
    }
}
