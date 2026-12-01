<?php

namespace App\Domain\Chatbot\Services;

/**
 * Conservative question normalization for FAQ dedupe and matching.
 *
 * Does not claim to understand Sinhala/Singlish paraphrases — only harmless
 * case/whitespace/punctuation folding plus a stable hash key.
 */
class FaqQuestionNormalizer
{
    public const MAX_NORMALIZED_LENGTH = 500;

    public function normalize(string $question): string
    {
        $text = mb_strtolower(trim($question));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        // Strip common punctuation while preserving letters/numbers across scripts.
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if (mb_strlen($text) > self::MAX_NORMALIZED_LENGTH) {
            $text = mb_substr($text, 0, self::MAX_NORMALIZED_LENGTH);
        }

        return $text;
    }

    public function key(string $question): string
    {
        $normalized = $this->normalize($question);

        return hash('sha256', $normalized);
    }

    /**
     * @return list<string>
     */
    public function tokens(string $question): array
    {
        $normalized = $this->normalize($question);
        if ($normalized === '') {
            return [];
        }

        $parts = preg_split('/\s+/u', $normalized) ?: [];

        return array_values(array_filter($parts, static fn (string $token): bool => mb_strlen($token) >= 2));
    }
}
