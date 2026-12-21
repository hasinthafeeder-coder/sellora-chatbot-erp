<?php

namespace App\Domain\Billing\Enums;

enum BillingPaymentKind: string
{
    case Subscription = 'subscription';
    case CreditTopUp = 'credit_topup';
}
