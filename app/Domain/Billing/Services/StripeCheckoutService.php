<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingPaymentKind;
use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingStripeCustomer;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Stripe\Checkout\Session as StripeCheckoutSession;

/**
 * Creates Stripe Checkout Sessions. Never grants entitlements.
 */
class StripeCheckoutService
{
    public function __construct(
        private readonly StripeCatalogService $catalog,
        private readonly StripeClientFactory $stripe,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionBillingService $subscriptions,
    ) {}

    /**
     * @return array{purchase: BillingPaymentPurchase, checkout_url: string}
     */
    public function beginSubscriptionCheckout(Business $business, User $actor): array
    {
        if (! $this->catalog->subscriptionCheckoutAvailable()) {
            throw new BillingException('Stripe subscription checkout is not configured for this deployment.');
        }

        $owner = $this->billingOwners->resolveForBusiness($business);
        $eligibility = $this->subscriptions->evaluateEligibility($business);
        if ($eligibility['eligible']) {
            throw new BillingException(
                'This billing owner already has an eligible subscription. Manage renewal from the billing account or wait until the current period ends.'
            );
        }

        $this->assertNoOpenSubscriptionCheckout($owner);

        $plan = $this->catalog->subscriptionPlan();
        $idempotencyKey = 'sub_checkout:'.$business->id.':'.Str::uuid()->toString();

        $purchase = $this->createPendingPurchase(
            business: $business,
            actor: $actor,
            kind: BillingPaymentKind::Subscription,
            packageCode: $plan['plan_code'],
            amount: $plan['display_amount'],
            currency: $plan['currency'],
            creditAmount: null,
            stripePriceId: $plan['stripe_price_id'],
            idempotencyKey: $idempotencyKey,
            billingOwnerId: $owner->id,
        );

        $customerId = $this->resolveOrCreateStripeCustomer($business, $actor, $owner);
        $successUrl = url((string) config('stripe.checkout.subscription_success_path')).'?session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = url((string) config('stripe.checkout.subscription_cancel_path')).'?purchase='.$purchase->id;

        $session = $this->stripe->make()->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $customerId,
            'line_items' => [
                [
                    'price' => $plan['stripe_price_id'],
                    'quantity' => 1,
                ],
            ],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => (string) $purchase->id,
            'metadata' => [
                'bizbot_purchase_id' => (string) $purchase->id,
                'bizbot_business_id' => (string) $business->id,
                'bizbot_billing_owner_id' => (string) $owner->id,
                'bizbot_kind' => BillingPaymentKind::Subscription->value,
                'bizbot_plan_code' => $plan['plan_code'],
            ],
            'subscription_data' => [
                'metadata' => [
                    'bizbot_purchase_id' => (string) $purchase->id,
                    'bizbot_business_id' => (string) $business->id,
                    'bizbot_billing_owner_id' => (string) $owner->id,
                    'bizbot_plan_code' => $plan['plan_code'],
                ],
            ],
        ], [
            'idempotency_key' => $idempotencyKey,
        ]);

        return $this->attachCheckoutSession($purchase, $session, $customerId);
    }

    /**
     * @return array{purchase: BillingPaymentPurchase, checkout_url: string}
     */
    public function beginCreditTopUpCheckout(Business $business, User $actor, string $packageCode): array
    {
        if (! $this->catalog->creditTopUpAvailable()) {
            throw new BillingException('AI credit top-up checkout is not configured for this deployment.');
        }

        $pack = $this->catalog->resolveCreditPack($packageCode);
        $owner = $this->billingOwners->resolveForBusiness($business);
        $idempotencyKey = 'topup_checkout:'.$business->id.':'.$pack['code'].':'.Str::uuid()->toString();

        $purchase = $this->createPendingPurchase(
            business: $business,
            actor: $actor,
            kind: BillingPaymentKind::CreditTopUp,
            packageCode: $pack['code'],
            amount: $pack['display_amount'],
            currency: $pack['currency'],
            creditAmount: $pack['credit_amount'],
            stripePriceId: $pack['stripe_price_id'],
            idempotencyKey: $idempotencyKey,
            billingOwnerId: $owner->id,
        );

        $customerId = $this->resolveOrCreateStripeCustomer($business, $actor, $owner);
        $successUrl = url((string) config('stripe.checkout.success_path')).'?session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = url((string) config('stripe.checkout.cancel_path')).'?purchase='.$purchase->id;

        $session = $this->stripe->make()->checkout->sessions->create([
            'mode' => 'payment',
            'customer' => $customerId,
            'line_items' => [
                [
                    'price' => $pack['stripe_price_id'],
                    'quantity' => 1,
                ],
            ],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => (string) $purchase->id,
            'metadata' => [
                'bizbot_purchase_id' => (string) $purchase->id,
                'bizbot_business_id' => (string) $business->id,
                'bizbot_billing_owner_id' => (string) $owner->id,
                'bizbot_kind' => BillingPaymentKind::CreditTopUp->value,
                'bizbot_package_code' => $pack['code'],
                'bizbot_credit_amount' => $pack['credit_amount'],
            ],
            'payment_intent_data' => [
                'metadata' => [
                    'bizbot_purchase_id' => (string) $purchase->id,
                    'bizbot_business_id' => (string) $business->id,
                    'bizbot_package_code' => $pack['code'],
                ],
            ],
        ], [
            'idempotency_key' => $idempotencyKey,
        ]);

        return $this->attachCheckoutSession($purchase, $session, $customerId);
    }

    /**
     * A second live Checkout Session could be paid alongside the first and
     * double-charge the billing owner for the same period.
     */
    private function assertNoOpenSubscriptionCheckout(BillingOwner $owner): void
    {
        $openSince = now()->utc()->subHours(max(1, (int) config('stripe.checkout.session_ttl_hours', 24)));

        $open = BillingPaymentPurchase::query()
            ->where('billing_owner_id', $owner->id)
            ->where('kind', BillingPaymentKind::Subscription)
            ->where(function ($q) use ($openSince): void {
                $q->where('status', BillingPaymentStatus::Paid)
                    ->orWhere(function ($pending) use ($openSince): void {
                        $pending->whereIn('status', [
                            BillingPaymentStatus::Pending,
                            BillingPaymentStatus::CheckoutCreated,
                        ])->where('created_at', '>=', $openSince);
                    });
            })
            ->exists();

        if ($open) {
            throw new BillingException(
                'A subscription checkout is already in progress for this billing owner. Complete or cancel it before starting another.'
            );
        }
    }

    private function createPendingPurchase(
        Business $business,
        User $actor,
        BillingPaymentKind $kind,
        string $packageCode,
        string $amount,
        string $currency,
        ?string $creditAmount,
        string $stripePriceId,
        string $idempotencyKey,
        int $billingOwnerId,
    ): BillingPaymentPurchase {
        $amount = Money::of($amount, 'Purchase amount');
        if (Money::compare($amount, Money::zero()) <= 0) {
            throw new InvalidArgumentException('Purchase amount must be greater than zero.');
        }

        if ($creditAmount !== null) {
            $creditAmount = Money::of($creditAmount, 'Credit amount');
            if (Money::compare($creditAmount, Money::zero()) <= 0) {
                throw new InvalidArgumentException('Credit amount must be greater than zero.');
            }
        }

        return BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'billing_owner_id' => $billingOwnerId,
            'initiated_by_user_id' => $actor->id,
            'kind' => $kind,
            'package_code' => $packageCode,
            'status' => BillingPaymentStatus::Pending,
            'amount' => $amount,
            'currency' => strtoupper($currency),
            'credit_amount' => $creditAmount,
            'stripe_price_id' => $stripePriceId,
            'idempotency_key' => $idempotencyKey,
            'metadata' => [
                'created_via' => 'stripe_checkout',
            ],
        ]);
    }

    /**
     * @return array{purchase: BillingPaymentPurchase, checkout_url: string}
     */
    private function attachCheckoutSession(
        BillingPaymentPurchase $purchase,
        StripeCheckoutSession $session,
        string $customerId,
    ): array {
        $url = is_string($session->url ?? null) ? $session->url : '';
        if ($url === '') {
            throw new BillingException('Stripe Checkout Session did not return a redirect URL.');
        }

        $purchase->status = BillingPaymentStatus::CheckoutCreated;
        $purchase->stripe_checkout_session_id = (string) $session->id;
        $purchase->stripe_customer_id = $customerId;
        $purchase->checkout_created_at = now()->utc();
        $meta = $purchase->metadata ?? [];
        $meta['stripe_checkout_mode'] = (string) ($session->mode ?? '');
        $purchase->metadata = $meta;
        $purchase->save();

        return [
            'purchase' => $purchase->fresh(),
            'checkout_url' => $url,
        ];
    }

    private function resolveOrCreateStripeCustomer(
        Business $business,
        User $actor,
        BillingOwner $owner,
    ): string {
        $existing = BillingStripeCustomer::query()
            ->where('billing_owner_id', $owner->id)
            ->orderBy('id')
            ->first();

        if ($existing === null) {
            $existing = BillingStripeCustomer::query()
                ->where('business_id', $business->id)
                ->first();
        }

        if ($existing !== null) {
            if ($existing->billing_owner_id === null) {
                $existing->billing_owner_id = $owner->id;
                $existing->save();
            }

            return $existing->stripe_customer_id;
        }

        try {
            return DB::transaction(function () use ($business, $actor, $owner): string {
                $locked = BillingStripeCustomer::query()
                    ->where('billing_owner_id', $owner->id)
                    ->lockForUpdate()
                    ->orderBy('id')
                    ->first();

                if ($locked === null) {
                    $locked = BillingStripeCustomer::query()
                        ->where('business_id', $business->id)
                        ->lockForUpdate()
                        ->first();
                }

                if ($locked !== null) {
                    if ($locked->billing_owner_id === null) {
                        $locked->billing_owner_id = $owner->id;
                        $locked->save();
                    }

                    return $locked->stripe_customer_id;
                }

                $customer = $this->stripe->make()->customers->create([
                    'name' => $business->name,
                    'email' => $actor->email,
                    'metadata' => [
                        'bizbot_business_id' => (string) $business->id,
                        'bizbot_billing_owner_id' => (string) $owner->id,
                        'bizbot_user_id' => (string) $actor->id,
                    ],
                ]);

                BillingStripeCustomer::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'stripe_customer_id' => (string) $customer->id,
                    'created_by_user_id' => $actor->id,
                    'metadata' => [
                        'email' => $actor->email,
                    ],
                ]);

                return (string) $customer->id;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = BillingStripeCustomer::query()
                ->where('billing_owner_id', $owner->id)
                ->orderBy('id')
                ->first() ?? BillingStripeCustomer::query()
                ->where('business_id', $business->id)
                ->first();
            if ($replay !== null) {
                return $replay->stripe_customer_id;
            }

            throw new BillingException('Stripe customer unique constraint violated but row was not found.');
        }
    }
}
