<?php

namespace App\Domain\Billing\Enums;

enum BillingPaymentStatus: string
{
    case Pending = 'pending';
    case CheckoutCreated = 'checkout_created';
    case Paid = 'paid';
    case Fulfilled = 'fulfilled';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Refunded = 'refunded';
    case Disputed = 'disputed';
}
