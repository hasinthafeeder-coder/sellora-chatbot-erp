<?php

namespace App\Domain\Conversations\Enums;

enum HandoverReason: string
{
    case CustomerRequested = 'customer_requested';
    case AiUncertain = 'ai_uncertain';
    case ComplaintOrSensitive = 'complaint_or_sensitive';
    case StaffTakeover = 'staff_takeover';
    case ProviderFailure = 'provider_failure';

    public function label(): string
    {
        return match ($this) {
            self::CustomerRequested => 'Customer requested a human',
            self::AiUncertain => 'AI cannot confidently answer from available facts',
            self::ComplaintOrSensitive => 'Customer complaint or sensitive order/delivery issue',
            self::StaffTakeover => 'Staff manually requested takeover',
            self::ProviderFailure => 'AI provider failure — human attention recommended',
        };
    }
}
