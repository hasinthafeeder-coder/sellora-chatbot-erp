<?php

namespace App\Domain\Purchases\Enums;

/**
 * Minimal purchase lifecycle for Task 27 (implementation-phase decision per
 * SELLORA_BUSINESS_RULES_V1 §8). Not a full approval/payment matrix.
 *
 * Stock increases only when transitioning draft → received.
 */
enum PurchaseStatus: string
{
    case Draft = 'draft';
    case Received = 'received';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
