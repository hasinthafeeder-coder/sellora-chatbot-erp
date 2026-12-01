<?php

namespace App\Domain\Billing\Enums;

enum UsageLedgerEventType: string
{
    case Usage = 'usage';
    case Reversal = 'reversal';
    case Adjustment = 'adjustment';
}
