<?php

namespace App\Domain\Orders\Enums;

/**
 * Task 32 Phase F lifecycle event names. Events describe what already
 * happened; they never drive state changes.
 */
enum OrderLifecycleEventType: string
{
    case Confirmed = 'order.confirmed';
    case FulfilmentBatchCreated = 'order.fulfilment_batch_created';
    case PaymentStatusChanged = 'order.payment_status_changed';
    case InsufficientStockBlocked = 'order.insufficient_stock_blocked';
    case DeliveryRecorded = 'order.delivery_recorded';
    case DeliveryCorrected = 'order.delivery_corrected';
    case QuantityResolved = 'order.quantity_resolved';
    case ReturnReceived = 'order.return_received';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
