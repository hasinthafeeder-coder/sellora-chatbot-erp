<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Builds billing notification content and recipients for subscription events.
 *
 * Messages contain references, amounts and dates only — no card details,
 * bank login data, signatures or merchant secrets. Dedupe bases are derived
 * from stable identifiers so retries never notify twice.
 */
class SubscriptionNotifier
{
    private const TZ = 'Asia/Colombo';

    public function __construct(
        private readonly BillingNotificationService $notifications,
    ) {}

    public function enquirySubmitted(SubscriptionEnquiry $enquiry): void
    {
        $this->notifications->notifyAdmins(
            type: 'enquiry_submitted',
            dedupeBase: 'enquiry:'.$enquiry->id,
            subject: 'New subscription enquiry '.$enquiry->reference,
            lines: [
                'A new subscription enquiry was submitted.',
                'Reference: '.$enquiry->reference,
                'Plan: '.$enquiry->plan_name.' — quoted '.$enquiry->quoted_amount.' '.$enquiry->currency,
                'Business name (as entered): '.$enquiry->business_name,
                'Review contact details in the admin console.',
            ],
            actionUrl: route('admin.billing.enquiries.show', $enquiry),
        );

        $this->notifications->notifyCustomer(
            type: 'enquiry_received',
            dedupeBase: 'enquiry:'.$enquiry->id,
            email: $enquiry->email,
            subject: 'We received your subscription enquiry ('.$enquiry->reference.')',
            lines: [
                'Thank you — we received your subscription enquiry.',
                'Reference: '.$enquiry->reference,
                'Our team will contact you with bank transfer details. Your subscription is activated only after we manually verify the payment.',
                'Please quote this reference in your bank transfer description.',
            ],
        );
    }

    public function enquiryStatusChanged(SubscriptionEnquiry $enquiry, string $eventKey): void
    {
        $this->notifications->notifyCustomer(
            type: 'enquiry_status',
            dedupeBase: 'enquiry:'.$enquiry->id.':'.$eventKey,
            email: $enquiry->email,
            subject: 'Update on your subscription enquiry ('.$enquiry->reference.')',
            lines: array_values(array_filter([
                'Reference: '.$enquiry->reference,
                'Status: '.$enquiry->status->customerLabel(),
                $enquiry->customer_message,
            ])),
            actionUrl: $enquiry->submitted_business_id !== null ? route('billing.bank-transfer') : null,
        );
    }

    public function transferSlipSubmitted(SubscriptionEnquiry $enquiry, string $eventKey): void
    {
        $dedupe = 'enquiry:'.$enquiry->id.':'.$eventKey;

        $this->notifications->notifyAdmins(
            type: 'transfer_slip_submitted',
            dedupeBase: $dedupe,
            subject: 'Check bank transfer '.$enquiry->reference,
            lines: [
                'A customer uploaded a bank slip. Confirm the money in the bank account before verifying the payment.',
                'Reference: '.$enquiry->reference,
                'Expected amount: '.$enquiry->quoted_amount.' '.$enquiry->currency,
                'Business: '.$enquiry->business_name,
            ],
            business: $enquiry->business,
            actionUrl: route('admin.billing.enquiries.show', $enquiry),
        );

        $this->notifications->notifyCustomer(
            type: 'transfer_slip_received',
            dedupeBase: $dedupe,
            email: $enquiry->email,
            subject: 'We received your bank slip ('.$enquiry->reference.')',
            lines: [
                'We received your bank slip and are checking the payment.',
                'Reference: '.$enquiry->reference,
                'Your subscription starts after we confirm the money in our bank account.',
            ],
            business: $enquiry->business,
            actionUrl: route('billing.bank-transfer'),
        );
    }

    public function manualSubscriptionActivated(SubscriptionEnquiry $enquiry, BillingSubscription $subscription): void
    {
        $this->notifications->notifyCustomer(
            type: 'subscription_activated',
            dedupeBase: 'subscription:'.$subscription->id,
            email: $enquiry->email,
            subject: 'Your subscription is active',
            lines: [
                'Your bank transfer was verified and your subscription period is active.',
                'Reference: '.$enquiry->reference,
                'Paid period: '.$this->date($subscription->current_period_starts_at).' to '.$this->date($subscription->current_period_ends_at),
                'Bank-transfer subscriptions do not renew automatically. We will remind you before the period ends.',
            ],
            business: $enquiry->business,
            actionUrl: route('billing.usage'),
        );
    }

    public function payHereActivated(PayHereAgreement $agreement, BillingSubscription $subscription): void
    {
        $this->customer($agreement, 'payhere_activated', 'subscription:'.$subscription->id, 'Your subscription is active', [
            'Your card authorization was confirmed by PayHere and your subscription is active.',
            'Paid period: '.$this->date($subscription->current_period_starts_at).' to '.$this->date($subscription->current_period_ends_at),
            'PayHere will charge '.$agreement->amount.' '.$agreement->currency.' monthly until you cancel automatic renewal.',
        ]);
    }

    public function payHereRenewed(PayHereAgreement $agreement, BillingSubscription $subscription): void
    {
        $this->customer($agreement, 'payhere_renewed', 'subscription:'.$subscription->id, 'Subscription renewed', [
            'Your monthly subscription payment was received.',
            'Paid period: '.$this->date($subscription->current_period_starts_at).' to '.$this->date($subscription->current_period_ends_at),
        ]);
    }

    public function payHereAuthorizationFailed(PayHereAgreement $agreement, string $dedupe): void
    {
        $this->customer($agreement, 'payhere_authorization_failed', $dedupe, 'Card authorization not completed', [
            'PayHere reported that the card authorization for your subscription was not completed. No subscription was activated.',
            'You can try again from the billing page or request a bank-transfer subscription instead.',
        ]);
    }

    public function payHereRenewalFailed(PayHereAgreement $agreement, string $dedupe): void
    {
        $this->customer($agreement, 'payhere_renewal_failed', $dedupe, 'Action required: subscription renewal payment failed', [
            'PayHere could not charge your card for this month\'s subscription renewal.',
            'Automated AI replies pause when your paid period ends until a renewal payment succeeds.',
            'Please make sure your card can be charged, or contact us to arrange a bank transfer.',
        ]);

        $this->admin($agreement, 'payhere_renewal_failed', $dedupe, 'PayHere renewal failed for '.$this->businessName($agreement), [
            'A PayHere recurring installment failed.',
            'Order: '.$agreement->order_id,
            'Reason reported: '.($agreement->last_failure_reason ?? 'not provided'),
        ]);
    }

    public function payHereCancellationRequested(PayHereAgreement $agreement): void
    {
        $this->admin($agreement, 'payhere_cancel_requested', 'agreement:'.$agreement->id.':cancel_requested', 'Cancel PayHere subscription for '.$this->businessName($agreement), [
            'The billing owner requested cancellation of automatic renewal.',
            'Sellora could not cancel it automatically (Subscription Manager API not configured or the API call failed). Cancel the subscription in the PayHere merchant portal, then mark it cancelled in the admin console.',
            'Order: '.$agreement->order_id,
            'PayHere subscription id: '.($agreement->payhere_subscription_id ?? 'not yet known'),
        ]);
    }

    public function payHereCancelled(PayHereAgreement $agreement, ?CarbonInterface $paidThrough): void
    {
        $this->customer($agreement, 'payhere_cancelled', 'agreement:'.$agreement->id.':cancelled', 'Automatic renewal cancelled', [
            'Automatic renewal of your subscription has been cancelled. No further card charges will be made by Sellora for this subscription.',
            $paidThrough !== null
                ? 'Your access continues until '.$this->date($paidThrough).'.'
                : 'There is no remaining paid period.',
        ]);
    }

    public function payHereChargeback(PayHereAgreement $agreement, string $paymentId): void
    {
        $this->admin($agreement, 'payhere_chargeback', 'payment:'.$paymentId.':chargeback', 'Chargeback on PayHere payment for '.$this->businessName($agreement), [
            'PayHere reported a chargeback for a subscription payment.',
            'Order: '.$agreement->order_id,
            'Payment id: '.$paymentId,
            'Access is not revoked automatically (no approved chargeback policy). Review and decide in the admin console.',
        ]);

        $this->customer($agreement, 'payhere_payment_reversed', 'payment:'.$paymentId.':chargeback', 'A subscription payment was reversed', [
            'PayHere reported that a subscription payment was reversed (chargeback). Our team will contact you if any action is needed.',
        ]);
    }

    public function payHereNeedsReview(PayHereAgreement $agreement, string $dedupe, string $reason): void
    {
        $this->admin($agreement, 'payhere_review_required', $dedupe, 'PayHere notification needs review for '.$this->businessName($agreement), [
            'A PayHere notification was recorded but not applied automatically.',
            'Order: '.$agreement->order_id,
            'Reason: '.$reason,
        ]);
    }

    public function unknownPayHereOrder(string $orderId): void
    {
        $this->notifications->notifyAdmins(
            type: 'payhere_unknown_order',
            dedupeBase: 'order:'.$orderId,
            subject: 'PayHere notification for an unknown order',
            lines: [
                'A signature-verified PayHere notification referenced an order that does not exist in Sellora.',
                'Order: '.mb_substr($orderId, 0, 64),
            ],
            actionUrl: route('admin.billing.subscriptions.index'),
        );
    }

    /**
     * $final is the second reminder, sent the day before a manually renewed period ends.
     */
    public function renewalReminder(Business $business, BillingOwner $owner, CarbonInterface $paidThrough, bool $autoRenews, bool $final = false): void
    {
        $user = User::query()->find($owner->owner_user_id);
        $dedupe = $this->paidThroughKey($owner, $paidThrough).($final ? ':final' : '');

        $this->notifications->notifyCustomer(
            type: $autoRenews ? 'upcoming_renewal' : 'subscription_expiring',
            dedupeBase: $dedupe,
            email: $user?->email,
            subject: match (true) {
                $autoRenews => 'Upcoming subscription renewal',
                $final => 'Last reminder: your subscription is about to end',
                default => 'Your subscription is ending soon',
            },
            lines: $autoRenews
                ? [
                    'Your subscription renews automatically through PayHere around '.$this->date($paidThrough).'.',
                    'Make sure your card can be charged to avoid an interruption.',
                ]
                : [
                    'Your paid subscription period ends on '.$this->date($paidThrough).'.',
                    'This subscription does not renew automatically. Renew from the billing page to keep automatic AI replies on.',
                    'Renewing early does not lose any paid days.',
                ],
            user: $user,
            business: $business,
            billingOwnerId: (int) $owner->id,
            actionUrl: route('billing.usage'),
        );
    }

    public function subscriptionExpired(Business $business, BillingOwner $owner, CarbonInterface $paidThrough): void
    {
        $user = User::query()->find($owner->owner_user_id);

        $this->notifications->notifyCustomer(
            type: 'subscription_expired',
            dedupeBase: $this->paidThroughKey($owner, $paidThrough),
            email: $user?->email,
            subject: 'Your subscription has ended',
            lines: [
                'Your paid subscription period ended on '.$this->date($paidThrough).'.',
                'Automatic AI replies are paused. New customer messages are still saved in your inbox.',
                'Renew from the billing page to turn automatic replies back on.',
            ],
            user: $user,
            business: $business,
            billingOwnerId: (int) $owner->id,
            actionUrl: route('billing.usage'),
        );
    }

    public function lowCredits(Business $business, BillingOwner $owner, bool $exhausted, string $available, string $cycleKey): void
    {
        $user = User::query()->find($owner->owner_user_id);

        $this->notifications->notifyCustomer(
            type: $exhausted ? 'ai_credits_exhausted' : 'ai_credits_low',
            dedupeBase: 'owner:'.$owner->id.':'.$cycleKey,
            email: $user?->email,
            subject: $exhausted ? 'Your AI credits are used up' : 'Your AI credits are running low',
            lines: [
                $exhausted
                    ? 'Automatic AI replies are paused because there are not enough AI credits left (LKR '.$available.').'
                    : 'LKR '.$available.' of your AI credits are left. Automatic AI replies pause when they run out.',
                'New customer messages are still saved in your inbox, so your team can answer them.',
                'Add credits or renew your subscription to keep automatic replies on.',
            ],
            user: $user,
            business: $business,
            billingOwnerId: (int) $owner->id,
            actionUrl: route('billing.usage'),
        );
    }

    /**
     * @param  list<string>  $lines
     */
    private function customer(PayHereAgreement $agreement, string $type, string $dedupe, string $subject, array $lines): void
    {
        $owner = $agreement->billingOwner ?? BillingOwner::query()->find($agreement->billing_owner_id);
        $user = $owner !== null ? User::query()->find($owner->owner_user_id) : null;

        $this->notifications->notifyCustomer(
            type: $type,
            dedupeBase: $dedupe,
            email: $user?->email,
            subject: $subject,
            lines: $lines,
            user: $user,
            business: $agreement->business,
            billingOwnerId: (int) $agreement->billing_owner_id,
            actionUrl: route('billing.usage'),
        );
    }

    /**
     * @param  list<string>  $lines
     */
    private function admin(PayHereAgreement $agreement, string $type, string $dedupe, string $subject, array $lines): void
    {
        $this->notifications->notifyAdmins(
            type: $type,
            dedupeBase: $dedupe,
            subject: $subject,
            lines: $lines,
            business: $agreement->business,
            billingOwnerId: (int) $agreement->billing_owner_id,
            actionUrl: route('admin.billing.subscriptions.agreements.show', $agreement),
        );
    }

    private function businessName(PayHereAgreement $agreement): string
    {
        return (string) ($agreement->business?->name ?? ('business #'.$agreement->business_id));
    }

    private function paidThroughKey(BillingOwner $owner, CarbonInterface $paidThrough): string
    {
        return 'owner:'.$owner->id.':paid_through:'.$paidThrough->utc()->format('Y-m-d\TH:i');
    }

    private function date(mixed $value): string
    {
        if (! $value instanceof CarbonInterface) {
            return '—';
        }

        return $value->copy()->timezone(self::TZ)->format('Y-m-d H:i').' (Asia/Colombo)';
    }
}
