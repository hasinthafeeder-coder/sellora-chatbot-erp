<?php

namespace App\Domain\Billing\Enums;

/**
 * Sales follow-up lifecycle for an enquiry-based (offline payment) subscription sale.
 *
 * Payment states are explicit and ordered: an enquiry, an expected transfer, or
 * evidence under review never counts as verified payment. Only PaymentVerified
 * may be activated, and only activation moves an enquiry to Approved.
 */
enum SubscriptionEnquiryStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case AwaitingBankTransfer = 'awaiting_bank_transfer';
    case PaymentUnderReview = 'payment_under_review';
    case PaymentVerified = 'payment_verified';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New enquiry',
            self::Contacted => 'Contacted',
            self::AwaitingBankTransfer => 'Awaiting bank transfer',
            self::PaymentUnderReview => 'Payment under review',
            self::PaymentVerified => 'Payment verified',
            self::Approved => 'Approved — subscription active',
            self::Rejected => 'Rejected',
            self::Closed => 'Closed',
        };
    }

    public function customerLabel(): string
    {
        return match ($this) {
            self::New, self::Contacted => 'Received — our team will contact you',
            self::AwaitingBankTransfer => 'Awaiting your bank transfer',
            self::PaymentUnderReview => 'Payment being verified by our team',
            self::PaymentVerified => 'Payment verified — activation pending',
            self::Approved => 'Subscription activated',
            self::Rejected => 'Not approved',
            self::Closed => 'Closed',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Approved, self::Rejected, self::Closed], true);
    }

    /**
     * Statuses reachable through a plain admin status change.
     * PaymentVerified and Approved are reachable only through their dedicated actions.
     *
     * @return list<self>
     */
    public function manualTransitions(): array
    {
        return match ($this) {
            self::New => [self::Contacted, self::AwaitingBankTransfer, self::Rejected, self::Closed],
            self::Contacted => [self::AwaitingBankTransfer, self::Rejected, self::Closed],
            self::AwaitingBankTransfer => [self::PaymentUnderReview, self::Contacted, self::Rejected, self::Closed],
            self::PaymentUnderReview => [self::AwaitingBankTransfer, self::Rejected],
            self::PaymentVerified => [self::Rejected],
            self::Approved, self::Rejected, self::Closed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->manualTransitions(), true);
    }

    /**
     * @return list<self>
     */
    public static function openStatuses(): array
    {
        return array_values(array_filter(self::cases(), fn (self $s) => ! $s->isTerminal()));
    }
}
