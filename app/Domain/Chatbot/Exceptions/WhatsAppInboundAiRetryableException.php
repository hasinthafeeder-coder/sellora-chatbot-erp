<?php

namespace App\Domain\Chatbot\Exceptions;

use App\Domain\AI\Enums\AiRequestOutcome;
use RuntimeException;
use Throwable;

/**
 * Signals that inbound WhatsApp AI processing failed in a retryable way.
 *
 * The webhook job should fail (not mark the event processed) so bounded queue
 * retries can re-enter AI without duplicating the inbound message.
 */
class WhatsAppInboundAiRetryableException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly AiRequestOutcome $outcome = AiRequestOutcome::Unknown,
        public readonly ?int $conversationId = null,
        public readonly ?int $webhookEventId = null,
        public readonly ?string $providerMessageId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
