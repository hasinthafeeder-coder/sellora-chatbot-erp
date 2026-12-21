<?php

namespace App\Domain\Billing\Enums;

enum CreditReservationStatus: string
{
    case Reserved = 'reserved';
    case Settled = 'settled';
    case Released = 'released';
    case Expired = 'expired';
}
