<?php

namespace App\Domain\Inventory\Enums;

enum StockMovementType: string
{
    case OpeningBalance = 'opening_balance';
    case Receipt = 'receipt';
    case Issue = 'issue';
    case Adjustment = 'adjustment';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
