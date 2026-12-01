<?php

namespace App\Domain\Chatbot\Data;

use App\Domain\Chatbot\Models\BusinessFaq;

/**
 * Result of tenant-scoped FAQ retrieval for a customer question.
 */
final class FaqMatchResult
{
    public function __construct(
        public readonly ?BusinessFaq $faq,
        public readonly string $method,
        public readonly float $score,
        public readonly bool $confident,
        public readonly ?string $ambiguityReason = null,
    ) {}

    public static function none(string $reason = 'no_match'): self
    {
        return new self(
            faq: null,
            method: $reason,
            score: 0.0,
            confident: false,
            ambiguityReason: null,
        );
    }

    public static function ambiguous(string $reason, float $score = 0.0): self
    {
        return new self(
            faq: null,
            method: 'ambiguous',
            score: $score,
            confident: false,
            ambiguityReason: $reason,
        );
    }

    public function matched(): bool
    {
        return $this->confident && $this->faq !== null;
    }
}
