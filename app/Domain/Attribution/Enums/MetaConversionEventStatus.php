<?php

namespace App\Domain\Attribution\Enums;

/**
 * Outbox lifecycle for one logical Meta conversion event.
 */
enum MetaConversionEventStatus: string
{
    /** Recorded; waiting for the worker. */
    case Pending = 'pending';

    /** Claimed by a worker under a lease; a send may be in flight. */
    case Processing = 'processing';

    /** Meta acknowledged the event (events_received). Not proof of attribution. */
    case Sent = 'sent';

    /** Retryable failure; will be retried at next_attempt_at. */
    case RetryScheduled = 'retry_scheduled';

    /** Permanent failure or retry budget exhausted. */
    case Failed = 'failed';

    /** A precondition (kill switch, module, connection, dataset) is unmet; re-evaluated later. */
    case Blocked = 'blocked';

    /** Not sendable under the approved contract (e.g. no observed ctwa_clid). Terminal. */
    case Skipped = 'skipped';

    /** Withdrawn before sending (opt-out, order no longer eligible). Terminal. */
    case Cancelled = 'cancelled';

    /** Outcome unknown after a send attempt; needs operator review before any resend. */
    case ActionRequired = 'action_required';

    /** Older than Meta's accepted event window before it could be sent. Terminal. */
    case Expired = 'expired';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Sent, self::Failed, self::Skipped, self::Cancelled, self::Expired], true);
    }

    /**
     * @return list<self>
     */
    public static function dispatchable(): array
    {
        return [self::Pending, self::RetryScheduled, self::Blocked];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
