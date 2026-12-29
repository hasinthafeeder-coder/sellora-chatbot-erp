<?php

namespace App\Domain\Integrations\Feeder\Enums;

enum FeederWebhookEventType: string
{
    case OrderDelivered = 'order.delivered';
    case OrderDeliveryFailed = 'order.delivery_failed';
    /** Reported cancellation: staff review only, never cancels the order. */
    case OrderCancelled = 'order.cancelled';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
