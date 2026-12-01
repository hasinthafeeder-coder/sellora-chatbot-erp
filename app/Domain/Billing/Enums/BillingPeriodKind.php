<?php

namespace App\Domain\Billing\Enums;

enum BillingPeriodKind: string
{
    case CalendarMonth = 'calendar_month';

    public function label(): string
    {
        return match ($this) {
            self::CalendarMonth => 'Calendar month',
        };
    }
}
