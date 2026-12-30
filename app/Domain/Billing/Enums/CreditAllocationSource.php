<?php

namespace App\Domain\Billing\Enums;

enum CreditAllocationSource: string
{
    case Welcome = 'welcome';
    case Renewal = 'renewal';
    case Purchased = 'purchased';
    case AdminAdjustment = 'admin_adjustment';

    public function label(): string
    {
        return match ($this) {
            self::Welcome => 'Welcome credits',
            self::Renewal => 'Monthly renewal credits',
            self::Purchased => 'Purchased prepaid credits',
            self::AdminAdjustment => 'Administrative adjustment',
        };
    }

    public function isRecognizedCashRevenue(): bool
    {
        return $this === self::Purchased;
    }
}
