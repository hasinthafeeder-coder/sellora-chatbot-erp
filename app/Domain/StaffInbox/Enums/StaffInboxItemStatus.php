<?php

namespace App\Domain\StaffInbox\Enums;

enum StaffInboxItemStatus: string
{
    case Open = 'open';
    case Assigned = 'assigned';
    case Resolved = 'resolved';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
