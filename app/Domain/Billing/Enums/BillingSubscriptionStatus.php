<?php

namespace App\Domain\Billing\Enums;

enum BillingSubscriptionStatus: string
{
    case Active = 'active';
    case Cancelled = 'cancelled';
    case Suspended = 'suspended';
    case Expired = 'expired';
    case PastDue = 'past_due';

    public function allowsAiWhenCreditsAvailable(): bool
    {
        return match ($this) {
            self::Active, self::Cancelled => true,
            self::Suspended, self::Expired, self::PastDue => false,
        };
    }
}
