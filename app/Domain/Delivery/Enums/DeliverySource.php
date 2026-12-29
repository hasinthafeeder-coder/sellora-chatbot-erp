<?php

namespace App\Domain\Delivery\Enums;

enum DeliverySource: string
{
    case Staff = 'staff';
    case Feeder = 'feeder';

    public function label(): string
    {
        return match ($this) {
            self::Staff => 'Staff',
            self::Feeder => 'Feeder',
        };
    }
}
