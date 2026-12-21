<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingPaymentKind;
use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingStripeWebhookEvent;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Verifies Stripe webhooks and fulfills purchases exactly once.
 *
 * Browser redirects never grant credits or activate subscriptions.
 */
class StripeWebhookProcessor
{
    public function __construct(
        private readonly CreditAllocationService $credits,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly BillingOwnerService $billingOwners,
    ) {}

    public function constructEvent(string $payload, string $signatureHeader): Event
    {
        $secret = trim((string) config('stripe.webhook_secret', ''));
        if ($secret === '') {
            throw new BillingException('Stripe webhook signing secret is not configured.');
        }

        try {
            return Webhook::constructEvent($payload, $signatureHeader, $secret);
        } catch (UnexpectedValueException $e) {
            throw new BillingException('Invalid Stripe webhook payload.', 0, $e);
        } catch (SignatureVerificationException $e) {
            throw new BillingException('Invalid Stripe webhook signature.', 0, $e);
        }
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string}
     */
    public function process(Event $event): array
    {
        $existing = BillingStripeWebhookEvent::query()
            ->where('stripe_event_id', $event->id)
            ->first();

        if ($existing !== null && $existing->processing_status === 'processed') {
            return [
                'status' => 'duplicate',
                'purchase_id' => $existing->related_purchase_id,
                'message' => 'Event already processed.',
            ];
        }

        if ($existing !== null && $existing->processing_status === 'ignored') {
            return [
                'status' => 'ignored',
                'purchase_id' => $existing->related_purchase_id,
                'message' => 'Event already ignored.',
            ];
        }

        try {
            $record = $this->beginEventRecord($event);
        } catch (UniqueConstraintViolationException) {
            $replay = BillingStripeWebhookEvent::query()
                ->where('stripe_event_id', $event->id)
                ->first();
            if ($replay !== null && in_array($replay->processing_status, ['processed', 'ignored'], true)) {
                return [
                    'status' => $replay->processing_status === 'processed' ? 'duplicate' : 'ignored',
                    'purchase_id' => $replay->related_purchase_id,
                    'message' => 'Event already handled.',
                ];
            }

            throw new BillingException('Webhook event insert raced without a recoverable row.');
        }

        try {
            $result = match ($event->type) {
                'checkout.session.completed' => $this->handleCheckoutSessionCompleted($event),
                'checkout.session.expired' => $this->handleCheckoutSessionExpired($event),
                'invoice.paid' => $this->handleInvoicePaid($event),
                'customer.subscription.updated' => $this->handleSubscriptionUpdated($event),
                'customer.subscription.deleted' => $this->handleSubscriptionDeleted($event),
                'charge.refunded' => $this->handleChargeRefunded($event),
                'charge.dispute.created' => $this->handleDisputeCreated($event),
                default => [
                    'status' => 'ignored',
                    'purchase_id' => null,
                    'message' => 'Unhandled event type.',
                ],
            };

            $record->processing_status = $result['status'] === 'ignored' ? 'ignored' : 'processed';
            $record->related_purchase_id = $result['purchase_id'];
            $record->related_checkout_session_id = $result['checkout_session_id'] ?? $record->related_checkout_session_id;
            $record->processed_at = now()->utc();
            $record->error_message = null;
            $record->save();

            return [
                'status' => $result['status'],
                'purchase_id' => $result['purchase_id'],
                'message' => $result['message'],
            ];
        } catch (\Throwable $e) {
            $record->processing_status = 'failed';
            $record->error_message = $this->redact($e->getMessage());
            $record->processed_at = now()->utc();
            $record->save();

            Log::warning('stripe.webhook.processing_failed', [
                'stripe_event_id' => $event->id,
                'type' => $event->type,
                'error' => $this->redact($e->getMessage()),
            ]);

            throw $e;
        }
    }

    private function beginEventRecord(Event $event): BillingStripeWebhookEvent
    {
        $object = $event->data->object ?? null;
        $checkoutSessionId = null;
        if (is_object($object) && isset($object->object) && $object->object === 'checkout.session') {
            $checkoutSessionId = isset($object->id) ? (string) $object->id : null;
        }

        return BillingStripeWebhookEvent::query()->create([
            'stripe_event_id' => $event->id,
            'type' => $event->type,
            'processing_status' => 'received',
            'related_checkout_session_id' => $checkoutSessionId,
            'payload_summary' => [
                'livemode' => (bool) ($event->livemode ?? false),
                'created' => $event->created ?? null,
                'object' => is_object($object) ? (string) ($object->object ?? '') : null,
            ],
            'received_at' => now()->utc(),
        ]);
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string, checkout_session_id?: string|null}
     */
    private function handleCheckoutSessionCompleted(Event $event): array
    {
        $session = $event->data->object;
        $sessionId = (string) ($session->id ?? '');
        $paymentStatus = (string) ($session->payment_status ?? '');

        $purchase = $this->findPurchaseForSession($session);
        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'No matching BizBot purchase for checkout session.',
                'checkout_session_id' => $sessionId !== '' ? $sessionId : null,
            ];
        }

        if ($paymentStatus !== 'paid' && $paymentStatus !== 'no_payment_required') {
            $purchase->status = BillingPaymentStatus::Failed;
            $purchase->failed_at = now()->utc();
            $meta = $purchase->metadata ?? [];
            $meta['stripe_payment_status'] = $paymentStatus;
            $purchase->metadata = $meta;
            $purchase->save();

            return [
                'status' => 'processed',
                'purchase_id' => $purchase->id,
                'message' => 'Checkout completed without paid status; purchase marked failed.',
                'checkout_session_id' => $sessionId,
            ];
        }

        return $this->fulfillPaidPurchase($purchase, $session);
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string, checkout_session_id?: string|null}
     */
    private function handleCheckoutSessionExpired(Event $event): array
    {
        $session = $event->data->object;
        $sessionId = (string) ($session->id ?? '');
        $purchase = $this->findPurchaseForSession($session);
        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Expired session without local purchase.',
                'checkout_session_id' => $sessionId !== '' ? $sessionId : null,
            ];
        }

        if (in_array($purchase->status, [BillingPaymentStatus::Fulfilled, BillingPaymentStatus::Paid], true)) {
            return [
                'status' => 'processed',
                'purchase_id' => $purchase->id,
                'message' => 'Purchase already paid/fulfilled; expiry ignored.',
                'checkout_session_id' => $sessionId,
            ];
        }

        $purchase->status = BillingPaymentStatus::Expired;
        $purchase->expired_at = now()->utc();
        $purchase->save();

        return [
            'status' => 'processed',
            'purchase_id' => $purchase->id,
            'message' => 'Purchase marked expired.',
            'checkout_session_id' => $sessionId,
        ];
    }

    /**
     * Renewal path: invoice.paid for an existing Stripe subscription.
     *
     * @return array{status: string, purchase_id: int|null, message: string}
     */
    private function handleInvoicePaid(Event $event): array
    {
        $invoice = $event->data->object;
        $billingReason = (string) ($invoice->billing_reason ?? '');
        $subscriptionId = isset($invoice->subscription) ? (string) $invoice->subscription : '';

        // First subscription invoice is fulfilled via checkout.session.completed.
        if ($billingReason === 'subscription_create') {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Initial subscription invoice handled via checkout session.',
            ];
        }

        if ($subscriptionId === '') {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Invoice without subscription id.',
            ];
        }

        $purchase = BillingPaymentPurchase::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->where('kind', BillingPaymentKind::Subscription)
            ->orderByDesc('id')
            ->first();

        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'No local subscription purchase for invoice.',
            ];
        }

        $business = Business::query()->find($purchase->business_id);
        if ($business === null) {
            throw new BillingException('Business missing for subscription renewal.');
        }

        $periodStart = isset($invoice->lines->data[0]->period->start)
            ? CarbonImmutable::createFromTimestampUTC((int) $invoice->lines->data[0]->period->start)
            : CarbonImmutable::now('UTC');
        $periodEnd = isset($invoice->lines->data[0]->period->end)
            ? CarbonImmutable::createFromTimestampUTC((int) $invoice->lines->data[0]->period->end)
            : $periodStart->addMonthNoOverflow();

        $idempotencyKey = 'stripe_invoice:'.(string) ($invoice->id ?? $event->id);
        $subscription = $this->subscriptions->activatePaidPeriod(
            business: $business,
            idempotencyKey: $idempotencyKey,
            periodStartsAt: $periodStart,
            periodEndsAt: $periodEnd,
            actor: null,
            paymentReference: 'stripe_invoice:'.(string) ($invoice->id ?? ''),
        );

        $meta = $purchase->metadata ?? [];
        $meta['last_invoice_id'] = (string) ($invoice->id ?? '');
        $purchase->stripe_invoice_id = (string) ($invoice->id ?? $purchase->stripe_invoice_id);
        $purchase->billing_subscription_id = $subscription->id;
        $purchase->metadata = $meta;
        $purchase->save();

        return [
            'status' => 'processed',
            'purchase_id' => $purchase->id,
            'message' => 'Subscription period renewed from invoice.paid.',
        ];
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string}
     */
    private function handleSubscriptionUpdated(Event $event): array
    {
        $subscription = $event->data->object;
        $subscriptionId = (string) ($subscription->id ?? '');
        $status = (string) ($subscription->status ?? '');

        $purchase = BillingPaymentPurchase::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->orderByDesc('id')
            ->first();

        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Subscription update without local purchase.',
            ];
        }

        $business = Business::query()->find($purchase->business_id);
        if ($business === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => $purchase->id,
                'message' => 'Business missing for subscription update.',
            ];
        }

        if (in_array($status, ['past_due', 'unpaid'], true)) {
            $this->subscriptions->markPastDue($business);
        }

        if ($status === 'canceled') {
            $this->subscriptions->cancelAtPeriodEnd($business);
        }

        return [
            'status' => 'processed',
            'purchase_id' => $purchase->id,
            'message' => 'Subscription status synchronized.',
        ];
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string}
     */
    private function handleSubscriptionDeleted(Event $event): array
    {
        $subscription = $event->data->object;
        $subscriptionId = (string) ($subscription->id ?? '');

        $purchase = BillingPaymentPurchase::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->orderByDesc('id')
            ->first();

        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Deleted subscription without local purchase.',
            ];
        }

        $business = Business::query()->find($purchase->business_id);
        if ($business !== null) {
            $this->subscriptions->cancelAtPeriodEnd($business);
        }

        return [
            'status' => 'processed',
            'purchase_id' => $purchase->id,
            'message' => 'Subscription cancellation recorded.',
        ];
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string}
     */
    private function handleChargeRefunded(Event $event): array
    {
        if (! (bool) config('stripe.refunds.restrict_credits_on_refund', true)) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Refund credit restriction disabled by configuration.',
            ];
        }

        $charge = $event->data->object;
        $paymentIntentId = isset($charge->payment_intent) ? (string) $charge->payment_intent : '';
        if ($paymentIntentId === '') {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Refund without payment intent.',
            ];
        }

        $purchase = BillingPaymentPurchase::query()
            ->where('stripe_payment_intent_id', $paymentIntentId)
            ->first();

        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Refund for unknown purchase.',
            ];
        }

        $this->restrictPurchaseCredits($purchase, 'refund');
        $purchase->status = BillingPaymentStatus::Refunded;
        $purchase->refunded_at = now()->utc();
        $purchase->save();

        return [
            'status' => 'processed',
            'purchase_id' => $purchase->id,
            'message' => 'Purchase marked refunded; related credits restricted.',
        ];
    }

    /**
     * @return array{status: string, purchase_id: int|null, message: string}
     */
    private function handleDisputeCreated(Event $event): array
    {
        if (! (bool) config('stripe.refunds.restrict_credits_on_dispute', true)) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Dispute credit restriction disabled by configuration.',
            ];
        }

        $dispute = $event->data->object;
        $paymentIntentId = isset($dispute->payment_intent) ? (string) $dispute->payment_intent : '';
        if ($paymentIntentId === '') {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Dispute without payment intent.',
            ];
        }

        $purchase = BillingPaymentPurchase::query()
            ->where('stripe_payment_intent_id', $paymentIntentId)
            ->first();

        if ($purchase === null) {
            return [
                'status' => 'ignored',
                'purchase_id' => null,
                'message' => 'Dispute for unknown purchase.',
            ];
        }

        $this->restrictPurchaseCredits($purchase, 'dispute');
        $purchase->status = BillingPaymentStatus::Disputed;
        $purchase->disputed_at = now()->utc();
        $purchase->save();

        return [
            'status' => 'processed',
            'purchase_id' => $purchase->id,
            'message' => 'Purchase marked disputed; related credits restricted.',
        ];
    }

    /**
     * @param  object  $session
     * @return array{status: string, purchase_id: int|null, message: string, checkout_session_id?: string|null}
     */
    private function fulfillPaidPurchase(BillingPaymentPurchase $purchase, object $session): array
    {
        return DB::transaction(function () use ($purchase, $session): array {
            /** @var BillingPaymentPurchase $locked */
            $locked = BillingPaymentPurchase::query()
                ->whereKey($purchase->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === BillingPaymentStatus::Fulfilled && $locked->fulfilled_at !== null) {
                return [
                    'status' => 'processed',
                    'purchase_id' => $locked->id,
                    'message' => 'Purchase already fulfilled.',
                    'checkout_session_id' => $locked->stripe_checkout_session_id,
                ];
            }

            $this->assertSessionMatchesPurchase($locked, $session);

            $locked->stripe_checkout_session_id = (string) ($session->id ?? $locked->stripe_checkout_session_id);
            $locked->stripe_customer_id = isset($session->customer)
                ? (string) $session->customer
                : $locked->stripe_customer_id;
            $locked->stripe_payment_intent_id = isset($session->payment_intent)
                ? (string) $session->payment_intent
                : $locked->stripe_payment_intent_id;
            $locked->stripe_subscription_id = isset($session->subscription)
                ? (string) $session->subscription
                : $locked->stripe_subscription_id;
            $locked->status = BillingPaymentStatus::Paid;
            $locked->paid_at = $locked->paid_at ?? now()->utc();
            $locked->save();

            $business = Business::query()->findOrFail($locked->business_id);
            $owner = $this->billingOwners->resolveForBusiness($business);
            if ($locked->billing_owner_id === null) {
                $locked->billing_owner_id = $owner->id;
                $locked->save();
            }
            $paymentReference = 'stripe_cs:'.$locked->stripe_checkout_session_id;

            if ($locked->kind === BillingPaymentKind::CreditTopUp) {
                $creditAmount = Money::of((string) $locked->credit_amount, 'Purchased credit amount');
                $allocation = $this->credits->allocatePurchasedCredits(
                    business: $business,
                    amount: $creditAmount,
                    verifiedPaymentReference: $paymentReference,
                    idempotencyKey: 'stripe_purchase:'.$locked->id,
                    actor: null,
                    reason: 'Stripe Checkout prepaid AI credits (package '.$locked->package_code.')',
                );

                $locked->credit_allocation_id = $allocation->id;
                $locked->status = BillingPaymentStatus::Fulfilled;
                $locked->fulfilled_at = now()->utc();
                $locked->save();

                return [
                    'status' => 'processed',
                    'purchase_id' => $locked->id,
                    'message' => 'Credit top-up fulfilled.',
                    'checkout_session_id' => $locked->stripe_checkout_session_id,
                ];
            }

            if ($locked->kind === BillingPaymentKind::Subscription) {
                $periodStart = CarbonImmutable::now('UTC');
                $periodEnd = $periodStart->addMonthNoOverflow();

                if (isset($session->subscription) && is_string($session->subscription)) {
                    // Period bounds refined later by invoice.paid / subscription events when available.
                }

                $subscription = $this->subscriptions->activatePaidPeriod(
                    business: $business,
                    idempotencyKey: 'stripe_purchase:'.$locked->id,
                    periodStartsAt: $periodStart,
                    periodEndsAt: $periodEnd,
                    actor: null,
                    paymentReference: $paymentReference,
                );

                $locked->billing_subscription_id = $subscription->id;
                $locked->status = BillingPaymentStatus::Fulfilled;
                $locked->fulfilled_at = now()->utc();
                $locked->save();

                return [
                    'status' => 'processed',
                    'purchase_id' => $locked->id,
                    'message' => 'Subscription activated.',
                    'checkout_session_id' => $locked->stripe_checkout_session_id,
                ];
            }

            throw new BillingException('Unsupported purchase kind for fulfillment.');
        });
    }

    private function assertSessionMatchesPurchase(BillingPaymentPurchase $purchase, object $session): void
    {
        $metaBusinessId = isset($session->metadata->bizbot_business_id)
            ? (string) $session->metadata->bizbot_business_id
            : null;
        if ($metaBusinessId !== null && $metaBusinessId !== (string) $purchase->business_id) {
            throw new BillingException('Stripe session business metadata does not match purchase.');
        }

        $metaPurchaseId = isset($session->metadata->bizbot_purchase_id)
            ? (string) $session->metadata->bizbot_purchase_id
            : null;
        if ($metaPurchaseId !== null && $metaPurchaseId !== (string) $purchase->id) {
            throw new BillingException('Stripe session purchase metadata does not match purchase.');
        }

        $currency = isset($session->currency) ? strtoupper((string) $session->currency) : null;
        if ($currency !== null && $currency !== strtoupper((string) $purchase->currency)) {
            throw new BillingException('Stripe session currency does not match purchase.');
        }

        if (isset($session->amount_total) && $session->amount_total !== null) {
            $expectedMinor = (int) (string) BigDecimal::of(Money::of((string) $purchase->amount, 'Purchase amount'))
                ->multipliedBy(100)
                ->toScale(0, RoundingMode::HalfUp);
            if ((int) $session->amount_total !== $expectedMinor) {
                throw new BillingException('Stripe session amount does not match purchase.');
            }
        }
    }

    private function findPurchaseForSession(object $session): ?BillingPaymentPurchase
    {
        $sessionId = isset($session->id) ? (string) $session->id : '';
        if ($sessionId !== '') {
            $bySession = BillingPaymentPurchase::query()
                ->where('stripe_checkout_session_id', $sessionId)
                ->first();
            if ($bySession !== null) {
                return $bySession;
            }
        }

        $purchaseId = null;
        if (isset($session->metadata->bizbot_purchase_id)) {
            $purchaseId = (int) $session->metadata->bizbot_purchase_id;
        } elseif (isset($session->client_reference_id)) {
            $purchaseId = (int) $session->client_reference_id;
        }

        if ($purchaseId) {
            return BillingPaymentPurchase::query()->find($purchaseId);
        }

        return null;
    }

    private function restrictPurchaseCredits(BillingPaymentPurchase $purchase, string $reason): void
    {
        if ($purchase->credit_allocation_id === null) {
            return;
        }

        DB::transaction(function () use ($purchase, $reason): void {
            $allocation = BillingCreditAllocation::query()
                ->whereKey($purchase->credit_allocation_id)
                ->lockForUpdate()
                ->first();

            if ($allocation === null) {
                return;
            }

            $allocation->is_restricted = true;
            $meta = $allocation->metadata ?? [];
            $meta['restricted_reason'] = $reason;
            $meta['restricted_at'] = now()->utc()->toIso8601String();
            $meta['restricted_purchase_id'] = $purchase->id;
            $allocation->metadata = $meta;
            $allocation->save();
        });
    }

    private function redact(string $message): string
    {
        return preg_replace('/(sk_live_|sk_test_|whsec_)[A-Za-z0-9_]+/', '$1[REDACTED]', $message) ?? $message;
    }
}
