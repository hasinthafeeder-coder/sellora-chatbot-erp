<?php

namespace App\Domain\Billing\Enums;

/**
 * Lifecycle of a PayHere recurring authorization as known to Sellora.
 *
 * Only verified notifications move an agreement out of PendingAuthorization.
 * Browser return/cancel redirects can at most mark a pending attempt Abandoned.
 */
enum PayHereAgreementStatus: string
{
    case PendingAuthorization = 'pending_authorization';
    case Active = 'active';
    case PaymentFailed = 'payment_failed';
    case CancelRequested = 'cancel_requested';
    case Cancelled = 'cancelled';
    case Stopped = 'stopped';
    case Completed = 'completed';
    case AuthorizationFailed = 'authorization_failed';
    case Abandoned = 'abandoned';

    public function label(): string
    {
        return match ($this) {
            self::PendingAuthorization => 'Pending authorization',
            self::Active => 'Active (automatic renewal)',
            self::PaymentFailed => 'Renewal payment failed',
            self::CancelRequested => 'Cancellation requested',
            self::Cancelled => 'Cancelled',
            self::Stopped => 'Stopped by PayHere',
            self::Completed => 'Completed',
            self::AuthorizationFailed => 'Authorization failed',
            self::Abandoned => 'Abandoned',
        };
    }

    public function customerLabel(): string
    {
        return match ($this) {
            self::PendingAuthorization => 'Waiting for PayHere to confirm your card authorization',
            self::Active => 'Automatic monthly renewal is active',
            self::PaymentFailed => 'Your latest renewal payment failed — action required',
            self::CancelRequested => 'Cancellation requested — automatic renewal is being stopped',
            self::Cancelled => 'Automatic renewal cancelled',
            self::Stopped => 'Automatic renewal stopped by PayHere',
            self::Completed => 'Recurring plan completed',
            self::AuthorizationFailed => 'Card authorization was not completed',
            self::Abandoned => 'Checkout not completed',
        };
    }

    /**
     * Agreements that may still be charged by PayHere.
     *
     * @return list<self>
     */
    public static function chargeable(): array
    {
        return [self::Active, self::PaymentFailed, self::CancelRequested];
    }

    /**
     * Agreements that block starting a new authorization for the same owner.
     *
     * @return list<self>
     */
    public static function blocking(): array
    {
        return [self::PendingAuthorization, self::Active, self::PaymentFailed, self::CancelRequested];
    }

    public function isChargeable(): bool
    {
        return in_array($this, self::chargeable(), true);
    }
}
