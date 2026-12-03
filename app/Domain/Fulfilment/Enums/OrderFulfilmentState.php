<?php

namespace App\Domain\Fulfilment\Enums;

/**
 * Computed fulfilment dimension of an order (spec §7.2). Never stored in
 * `orders.status`.
 */
enum OrderFulfilmentState: string
{
    case None = 'none';
    case Partial = 'partial';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Not fulfilled',
            self::Partial => 'Partially fulfilled',
            self::Completed => 'Fulfilled',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::None => 'neutral',
            self::Partial => 'warning',
            self::Completed => 'success',
        };
    }
}
