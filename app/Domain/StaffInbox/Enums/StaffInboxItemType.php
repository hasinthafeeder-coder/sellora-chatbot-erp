<?php

namespace App\Domain\StaffInbox\Enums;

enum StaffInboxItemType: string
{
    case InsufficientStockConfirm = 'insufficient_stock_confirm';
    case CustomerChangeRequest = 'customer_change_request';
    case PaymentReview = 'payment_review';
    case OrderLifecycle = 'order_lifecycle';
    case DeliveryReview = 'delivery_review';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
