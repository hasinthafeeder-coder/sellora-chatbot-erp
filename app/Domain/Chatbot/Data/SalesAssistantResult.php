<?php

namespace App\Domain\Chatbot\Data;

/**
 * Sales assistant turn result with usage-attribution readiness metadata.
 *
 * Token counts / costs are null unless a future provider path supplies them.
 * Never fabricate credit consumption.
 */
final class SalesAssistantResult
{
    /**
     * @param  array{
     *     business_id: int,
     *     conversation_id: int|null,
     *     provider: string,
     *     model: string|null,
     *     request_id: string,
     *     outcome: string,
     *     provider_usage: array<string, mixed>|null,
     *     error_class: string|null
     * }  $attribution
     */
    public function __construct(
        public readonly bool $success,
        public readonly string $reply,
        public readonly array $attribution,
    ) {}

    public function failed(): bool
    {
        return ! $this->success;
    }
}
