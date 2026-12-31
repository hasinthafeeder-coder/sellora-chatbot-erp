<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Businesses\Models\Business;
use Carbon\CarbonImmutable;

/**
 * Customer-facing subscription state derived from server-side records only.
 *
 * Paid access comes from BillingSubscription periods; the PayHere agreement
 * only describes whether automatic renewal is set up and its last outcome.
 */
class SubscriptionStatusService
{
    public const STATE_NONE = 'none';

    public const STATE_PENDING = 'pending';

    public const STATE_ACTIVE = 'active';

    public const STATE_ACTION_REQUIRED = 'action_required';

    public const STATE_CANCELLED = 'cancelled';

    public const STATE_EXPIRED = 'expired';

    public function __construct(
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionBillingService $subscriptions,
    ) {}

    /**
     * @return array{
     *     state: string,
     *     tone: string,
     *     label: string,
     *     description: string,
     *     method: string|null,
     *     paid_through: CarbonImmutable|null,
     *     auto_renews: bool,
     *     renewal_due: bool,
     *     next_charge_date: string|null,
     *     agreement: PayHereAgreement|null,
     *     can_cancel_auto_renewal: bool
     * }
     */
    public function forBusiness(Business $business): array
    {
        $owner = $this->billingOwners->resolveForBusiness($business);
        $paidThrough = $this->subscriptions->paidThroughFor($business);
        $now = CarbonImmutable::now('UTC');
        $hasPaidAccess = $paidThrough !== null && $paidThrough->greaterThan($now);

        $agreement = PayHereAgreement::query()
            ->where('billing_owner_id', $owner->id)
            ->where('status', '!=', PayHereAgreementStatus::Abandoned->value)
            ->orderByDesc('id')
            ->first();

        $latestPeriod = BillingSubscription::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->orderByDesc('current_period_ends_at')
            ->first();
        $method = $latestPeriod !== null ? ($latestPeriod->metadata['payment_method'] ?? null) : null;

        $base = [
            'method' => $method,
            'paid_through' => $paidThrough,
            'auto_renews' => false,
            // The customer must act: the paid period ends soon and no card will be charged.
            'renewal_due' => $hasPaidAccess
                && $paidThrough->lessThanOrEqualTo($now->addDays(max(1, (int) config('sellora.billing.renewal_reminder_days', 7))))
                && ! in_array($agreement?->status, [PayHereAgreementStatus::Active, PayHereAgreementStatus::PaymentFailed], true),
            'next_charge_date' => $agreement?->next_charge_date?->format('Y-m-d'),
            'agreement' => $agreement,
            'can_cancel_auto_renewal' => false,
        ];

        if ($agreement !== null && $agreement->status === PayHereAgreementStatus::PendingAuthorization) {
            return $base + [
                'state' => self::STATE_PENDING,
                'tone' => 'info',
                'label' => 'Card authorization pending',
                'description' => 'We are waiting for PayHere to confirm your card authorization. Your subscription activates only after a verified confirmation from PayHere.',
            ];
        }

        if ($agreement !== null && $agreement->status === PayHereAgreementStatus::PaymentFailed) {
            return array_merge($base, [
                'state' => self::STATE_ACTION_REQUIRED,
                'tone' => 'danger',
                'label' => 'Action required: renewal payment failed',
                'description' => $hasPaidAccess
                    ? 'PayHere could not charge your card. Access continues until your paid period ends; PayHere may retry the charge.'
                    : 'PayHere could not charge your card and your paid period has ended. Automated AI replies are paused until a payment succeeds.',
                'can_cancel_auto_renewal' => true,
                'auto_renews' => true,
            ]);
        }

        if ($agreement !== null && $agreement->status === PayHereAgreementStatus::Active && $hasPaidAccess) {
            return array_merge($base, [
                'state' => self::STATE_ACTIVE,
                'tone' => 'success',
                'label' => 'Active — renews automatically via PayHere',
                'description' => 'Your card is charged monthly by PayHere. Each verified payment extends your subscription by one month.',
                'auto_renews' => true,
                'can_cancel_auto_renewal' => true,
            ]);
        }

        if ($agreement !== null && $agreement->status === PayHereAgreementStatus::CancelRequested) {
            return $base + [
                'state' => self::STATE_CANCELLED,
                'tone' => 'warning',
                'label' => 'Cancellation requested',
                'description' => 'We received your request to stop automatic renewal and are processing it. Your access continues until the end of the paid period.',
            ];
        }

        if ($hasPaidAccess) {
            $autoRenewalEnded = $agreement !== null && in_array($agreement->status, [
                PayHereAgreementStatus::Cancelled,
                PayHereAgreementStatus::Stopped,
                PayHereAgreementStatus::Completed,
            ], true);

            return $base + [
                'state' => $autoRenewalEnded ? self::STATE_CANCELLED : self::STATE_ACTIVE,
                'tone' => $autoRenewalEnded ? 'warning' : 'success',
                'label' => $autoRenewalEnded
                    ? 'Active until period end — automatic renewal off'
                    : 'Active — manual renewal (bank transfer)',
                'description' => $autoRenewalEnded
                    ? 'Automatic renewal has ended. Your access continues until the end of the paid period.'
                    : 'This subscription does not renew automatically. Renew by bank transfer before the period ends.',
            ];
        }

        if ($paidThrough !== null) {
            return $base + [
                'state' => self::STATE_EXPIRED,
                'tone' => 'warning',
                'label' => 'Subscription expired',
                'description' => 'Your paid period has ended. Automated AI replies are paused until the subscription is renewed.',
            ];
        }

        return $base + [
            'state' => self::STATE_NONE,
            'tone' => 'neutral',
            'label' => 'No active subscription',
            'description' => 'Choose a payment method to start your subscription.',
        ];
    }
}
