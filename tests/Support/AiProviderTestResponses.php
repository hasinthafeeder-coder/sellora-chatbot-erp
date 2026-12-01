<?php

namespace Tests\Support;

use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;

/**
 * Shared helpers for sales + Task 36 extraction AI mocks.
 */
final class AiProviderTestResponses
{
    public static function isOrderExtractionPrompt(string $systemPrompt): bool
    {
        return str_contains($systemPrompt, 'Order extraction prompt')
            || str_contains($systemPrompt, 'structured order **proposal**')
            || str_contains($systemPrompt, 'Authoritative extraction catalog');
    }

    public static function notReadyExtraction(?string $model = null): AiProviderResponse
    {
        return new AiProviderResponse(
            text: '{"ready":false,"items":[]}',
            provider: 'gemini',
            model: $model ?? (string) config('ai.gemini.model', 'gemini-3.6-flash'),
            usage: AiTokenUsage::unavailable(),
        );
    }

    public static function salesText(string $text, ?string $model = null): AiProviderResponse
    {
        return new AiProviderResponse(
            text: $text,
            provider: 'gemini',
            model: $model ?? (string) config('ai.gemini.model', 'gemini-3.6-flash'),
            usage: AiTokenUsage::unavailable(),
        );
    }
}
