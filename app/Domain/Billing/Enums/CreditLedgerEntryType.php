<?php

namespace App\Domain\Billing\Enums;

enum CreditLedgerEntryType: string
{
    case Allocation = 'allocation';
    case Reservation = 'reservation';
    case Settlement = 'settlement';
    case Release = 'release';
    case Debit = 'debit';
    case Expiry = 'expiry';
    case Adjustment = 'adjustment';
}
