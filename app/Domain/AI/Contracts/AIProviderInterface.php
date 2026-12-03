<?php

namespace App\Domain\AI\Contracts;

use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Exceptions\AiGatewayException;

/**
 * Internal AI provider contract.
 *
 * Conversation services should prefer AiGatewayInterface. Providers implement
 * this adapter; only Gemini is available in the AI Sales Proof phase.
 */
interface AIProviderInterface
{
    /**
     * Generate a text completion from a system prompt and user message.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws AiGatewayException
     */
    public function complete(string $systemPrompt, string $userMessage, array $options = []): AiProviderResponse;

    /**
     * Convenience wrapper returning only assistant text.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws AiGatewayException
     */
    public function generate(string $systemPrompt, string $userMessage, array $options = []): string;

    /**
     * Provider identifier (e.g. "gemini").
     */
    public function name(): string;

    /**
     * Whether this provider can accept image attachments for multimodal generation.
     */
    public function supportsVision(): bool;
}
