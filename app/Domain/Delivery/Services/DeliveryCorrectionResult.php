<?php

namespace App\Domain\Delivery\Services;

use App\Domain\Delivery\Models\OrderDeliveryOutcome;

final class DeliveryCorrectionResult
{
    /**
     * @param  ?string  $conversion  DeliveredOrderConversionRecorder::RECONCILE_* (null on replay)
     */
    public function __construct(
        public readonly OrderDeliveryOutcome $outcome,
        public readonly ?string $conversion,
        public readonly bool $replayed,
    ) {}

    public function requiresReview(): bool
    {
        return in_array($this->conversion, ['review_required', 'error'], true);
    }
}
