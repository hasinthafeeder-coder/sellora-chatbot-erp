<?php

namespace App\Domain\Orders\Enums;

/**
 * Controlled initial order statuses only.
 *
 * Confirmation, cancellation, payment, and fulfillment statuses remain unlocked
 * under SELLORA_BUSINESS_RULES_V1 §32 and must not be invented here.
 */
enum OrderStatus: string
{
    /** Staff-created sales order that has not been confirmed as a sale. */
    case Draft = 'draft';

    /** AI/conversation proposal path (existing schema default). Not a confirmed sale. */
    case Proposed = 'proposed';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
