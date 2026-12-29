<?php

namespace App\Domain\Integrations\Feeder\Enums;

enum FeederWebhookEventStatus: string
{
    /** Authenticated and stored; not yet processed. */
    case Accepted = 'accepted';
    /** Applied through OrderDeliveryService. */
    case Processed = 'processed';
    /** Retained without applying (module disabled); re-checked on reprocessing. */
    case Held = 'held';
    /** Not applied; a staff inbox item explains why. */
    case ReviewRequired = 'review_required';
    /** Not applied because the connection is no longer active. */
    case Ignored = 'ignored';
    /** Unexpected error; retained for reprocessing. */
    case Failed = 'failed';

    /**
     * @return list<self>
     */
    public static function processable(): array
    {
        return [self::Accepted, self::Held, self::Failed];
    }
}
