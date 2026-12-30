<?php

namespace App\Domain\AI\Support;

/**
 * Groups every AI call made to answer one customer message.
 *
 * Derived from the inbound message, so queue retries and calls made before the
 * message row exists (vision, transcription) share the same key. Only meaningful
 * together with business_id.
 */
final class AiReplyKey
{
    public static function for(?string $providerMessageId, ?int $messageId = null): ?string
    {
        if ($providerMessageId !== null && $providerMessageId !== '') {
            // Provider ids can be long; hash to fit the column.
            return 'pm:'.sha1($providerMessageId);
        }

        return $messageId !== null ? 'msg:'.$messageId : null;
    }
}
