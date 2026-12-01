<?php

namespace App\Domain\Orders\Enums;

/**
 * Controlled initial order statuses only (`draft`, `proposed`).
 *
 * Sales lifecycle principles for confirmation / fulfilment are locked in
 * SELLORA_SALES_LIFECYCLE_DECISIONS_V1 (LD-1 – LD-17). Additional statuses must
 * not be invented here — Task 32 implementation remains blocked until its
 * specification is released.
 */
enum OrderStatus: string
{
    /** Staff-created sales order that has not been confirmed as a sale. */
    case Draft = 'draft';

    /** AI/conversation proposal path (existing schema default). Not a confirmed sale. */
    case Proposed = 'proposed';

    /**
     * Staff-facing presentation label. Does not change persisted status semantics.
     *
     * Proposed chatbot/staff proposals surface as "Pending Staff Review" until
     * Task 32 confirmation is specified and released (LD-1).
     */
    public function staffReviewLabel(): string
    {
        return match ($this) {
            self::Proposed => 'Pending Staff Review',
            self::Draft => 'Draft',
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
        };
    }

    public function isPendingStaffReview(): bool
    {
        return $this === self::Proposed;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
