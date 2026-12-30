<?php

namespace App\Domain\AI\Data;

/**
 * Internal AI gateway request contract for text-chat completions.
 */
final class AiGatewayRequest
{
    /**
     * @param  list<array{role: string, text: string}>  $history
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly string $systemPrompt,
        public readonly string $userMessage,
        public readonly array $history = [],
        public readonly ?string $model = null,
        public readonly ?string $correlationId = null,
        public readonly ?int $businessId = null,
        public readonly ?int $conversationId = null,
        public readonly array $options = [],
        // Shared by every call behind one customer reply (see AiReplyKey).
        public readonly ?string $replyKey = null,
        public readonly ?string $purpose = null,
    ) {}

    /**
     * Options passed through to the provider adapter (no secrets).
     *
     * @return array<string, mixed>
     */
    public function providerOptions(): array
    {
        $options = $this->options;
        $options['history'] = $this->history;

        if ($this->model !== null && $this->model !== '') {
            $options['model'] = $this->model;
        }

        return $options;
    }
}
