<?php

namespace App\Domain\Billing\Enums;

/**
 * Configurable billable unit for hybrid AI usage billing.
 *
 * Proposed default: successful_ai_reply — pending business approval.
 * Do not treat inbound, outbound delivery statuses, or AI generations as interchangeable.
 */
enum BillingUnit: string
{
    case SuccessfulAiReply = 'successful_ai_reply';

    public function label(): string
    {
        return match ($this) {
            self::SuccessfulAiReply => 'Successful AI reply',
        };
    }

    public function approvalStatus(): string
    {
        return match ($this) {
            self::SuccessfulAiReply => 'pending_business_approval',
        };
    }
}
