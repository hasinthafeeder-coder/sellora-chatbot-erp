<?php

namespace App\Domain\Orders\Enums;

/**
 * Controlled order commercial statuses (Task 32 Decision 1–2).
 *
 * Payment and fulfilment states are tracked separately — never encode them here.
 */
enum OrderStatus: string
{
    /** Staff-created sales order that has not been confirmed as a sale. */
    case Draft = 'draft';

    /** AI/conversation proposal path. Not a confirmed sale. */
    case Proposed = 'proposed';

    /** Staff-confirmed commercial order. Does not imply payment or fulfilment. */
    case Confirmed = 'confirmed';

    /**
     * Staff-facing presentation label.
     */
    public function staffReviewLabel(): string
    {
        return match ($this) {
            self::Proposed => 'Pending Staff Review',
            self::Draft => 'Draft',
            self::Confirmed => 'Confirmed',
        };
    }

    /**
     * Badge tone for the staff review label (presentation only).
     */
    public function staffReviewTone(): string
    {
        return match ($this) {
            self::Proposed => 'warning',
            self::Draft => 'neutral',
            self::Confirmed => 'success',
        };
    }

    public function isPendingStaffReview(): bool
    {
        return $this === self::Proposed;
    }

    public function isConfirmable(): bool
    {
        return $this === self::Draft || $this === self::Proposed;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
