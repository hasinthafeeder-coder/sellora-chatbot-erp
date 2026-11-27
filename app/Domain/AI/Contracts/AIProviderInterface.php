<?php

namespace App\Domain\AI\Contracts;

/**
 * Internal AI provider contract.
 *
 * Conversation services depend on this interface, never on a vendor SDK.
 * Only Gemini is implemented in the AI Sales Proof phase.
 */
interface AIProviderInterface
{
    /**
     * Generate a text completion from a system prompt and user message.
     *
     * @param  array<string, mixed>  $options
     */
    public function generate(string $systemPrompt, string $userMessage, array $options = []): string;

    /**
     * Provider identifier (e.g. "gemini").
     */
    public function name(): string;
}
