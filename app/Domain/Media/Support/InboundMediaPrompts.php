<?php

namespace App\Domain\Media\Support;

/**
 * Prompt text for inbound photos and voice notes, shared by the live message
 * path and sellora:ai-benchmark so both always send the same wording.
 */
final class InboundMediaPrompts
{
    public const TRANSCRIPTION_USER_MESSAGE = 'Transcribe this customer voice message.';

    public const UNINTELLIGIBLE_MARKER = '[UNINTELLIGIBLE]';

    public static function visionSystemPrompt(string $catalogBlock): string
    {
        return <<<PROMPT
You are Sellora's vision interpreter for a tenant sales assistant.

Produce a concise structured interpretation of the customer-sent photo for downstream sales handling.
Do NOT write the final customer-facing reply.
Do NOT confirm orders, invent quotes, or claim stock from the image alone.

Rules:
- Ground observations only in the approved business catalog and knowledge below.
- Never invent products, prices, or stock levels.
- Never claim the image proves identity or availability when evidence is insufficient.
- If unsure, say so clearly.
- Keep the interpretation concise.

{$catalogBlock}
PROMPT;
    }

    public static function visionUserMessage(?string $caption): string
    {
        $caption = trim((string) $caption);

        return $caption !== ''
            ? 'Customer caption: '.$caption."\n\nInterpret whether this photo may match any product in the business catalog. Never claim stock availability from the image alone."
            : 'The customer sent a product photo. Interpret whether it may match catalog items. Never claim stock availability from the image alone.';
    }

    /**
     * Build the customer-turn text that ConversationManager will process.
     * Preserves the original caption when present.
     */
    public static function imageCustomerText(?string $caption, string $interpretation): string
    {
        $parts = ['Customer sent a photo.'];

        if ($caption !== null && trim($caption) !== '') {
            $parts[] = 'Caption: '.trim($caption);
        }

        $parts[] = 'Photo interpretation: '.trim($interpretation);

        return implode("\n", $parts);
    }

    /**
     * MIME type to send to Gemini, or null when it does not accept the format.
     * See https://ai.google.dev/gemini-api/docs/audio (AMR is not supported).
     */
    public static function geminiAudioMime(string $mime): ?string
    {
        return match (strtolower(trim($mime))) {
            'audio/ogg' => 'audio/ogg',
            'audio/mpeg', 'audio/mp3' => 'audio/mpeg',
            'audio/mp4', 'audio/m4a' => 'audio/m4a',
            'audio/aac' => 'audio/aac',
            'audio/wav', 'audio/x-wav' => 'audio/wav',
            default => null,
        };
    }

    /**
     * Clean transcript, or null when the model found no usable speech.
     */
    public static function parseTranscript(string $text): ?string
    {
        $text = trim($text);

        return $text === '' || str_contains($text, self::UNINTELLIGIBLE_MARKER) ? null : $text;
    }
}
