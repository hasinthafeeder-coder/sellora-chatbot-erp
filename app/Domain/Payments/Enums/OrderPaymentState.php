<?php

namespace App\Domain\Payments\Enums;

/**
 * Order-level payment display state (denormalised on `orders.payment_status`).
 * Derived from payment records; confirmation never sets `paid`.
 */
enum OrderPaymentState: string
{
    case Unpaid = 'unpaid';
    case UnderReview = 'under_review';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';

    public static function fromStored(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Unpaid;
    }

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Unpaid',
            self::UnderReview => 'Under review',
            self::PartiallyPaid => 'Partially paid',
            self::Paid => 'Paid',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Unpaid => 'neutral',
            self::UnderReview, self::PartiallyPaid => 'warning',
            self::Paid => 'success',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
