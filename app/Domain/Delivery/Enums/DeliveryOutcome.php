<?php

namespace App\Domain\Delivery\Enums;

enum DeliveryOutcome: string
{
    case Delivered = 'delivered';
    case Failed = 'failed';
    /** Later successful attempt for units of a failed outcome (failed → delivered). */
    case Redelivered = 'redelivered';
    /** Reverses one earlier outcome line-for-line. */
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Delivered => 'Delivered',
            self::Failed => 'Delivery failed',
            self::Redelivered => 'Re-delivered',
            self::Voided => 'Voided',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Delivered, self::Redelivered => 'success',
            self::Failed => 'danger',
            self::Voided => 'neutral',
        };
    }

    /**
     * Per-unit counter effect of this outcome: [delivered delta, failed delta].
     * Voids apply the negated effect of the outcome they correct.
     *
     * @return array{0: int, 1: int}
     */
    public function counterEffect(): array
    {
        return match ($this) {
            self::Delivered => [1, 0],
            self::Failed => [0, 1],
            self::Redelivered => [1, -1],
            self::Voided => [0, 0],
        };
    }

    public function countsAsDelivery(): bool
    {
        return $this === self::Delivered || $this === self::Redelivered;
    }
}
