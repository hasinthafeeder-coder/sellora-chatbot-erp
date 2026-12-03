<?php

namespace App\Domain\Payments\Enums;

/**
 * Per-payment-record lifecycle (spec §7.3). Never encoded in `orders.status`.
 */
enum OrderPaymentStatus: string
{
    case Pending = 'pending';
    case UnderReview = 'under_review';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Insufficient = 'insufficient';

    /** Open records are not yet decided; at most one per order. */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::UnderReview;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::UnderReview => 'Under review',
            self::Paid => 'Paid',
            self::Rejected => 'Rejected',
            self::Insufficient => 'Insufficient',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'neutral',
            self::UnderReview => 'warning',
            self::Paid => 'success',
            self::Rejected, self::Insufficient => 'danger',
        };
    }

    /**
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [self::Pending->value, self::UnderReview->value];
    }
}
