<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\BillingPaymentKind;
use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingStripeWebhookEvent;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\StripeCheckoutService;
use App\Domain\Billing\Services\StripeClientFactory;
use App\Domain\Billing\Services\StripeWebhookProcessor;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\Checkout\Session as StripeSession;
use Stripe\Customer;
use Stripe\Event;
use Tests\TestCase;

class StripeCheckoutAndWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE = 'member';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'stripe.enabled' => true,
            'stripe.secret' => 'sk_test_bizbot_dummy',
            'stripe.webhook_secret' => 'whsec_test_bizbot_secret',
            'stripe.currency' => 'LKR',
            'stripe.subscription.enabled' => true,
            'stripe.subscription.stripe_price_id' => 'price_sub_test',
            'stripe.subscription.display_amount' => '2990.00',
            'stripe.subscription.plan_code' => 'sellora_standard',
            'stripe.subscription.welcome_credits' => '2000.00',
            'sellora.billing.payment_topup_enabled' => true,
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'stripe.credit_packs' => [
                'credits_5k' => [
                    'code' => 'credits_5k',
                    'label' => '5,000 AI credits',
                    'stripe_price_id' => 'price_topup_5k',
                    'credit_amount' => '5000.00',
                    'display_amount' => '5000.00',
                    'currency' => 'LKR',
                    'enabled' => true,
                ],
            ],
        ]);
    }

    public function test_checkout_creation_uses_server_side_price_and_does_not_grant_credits(): void
    {
        [$user, $business] = $this->memberBusiness();
        $this->mockStripeCheckoutSession('cs_test_topup_1', 'payment', 'https://checkout.stripe.test/pay/cs_test_topup_1');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.checkout.top-up'), ['package_code' => 'credits_5k'])
            ->assertRedirect('https://checkout.stripe.test/pay/cs_test_topup_1');

        $purchase = BillingPaymentPurchase::query()->first();
        $this->assertNotNull($purchase);
        $this->assertSame(BillingPaymentKind::CreditTopUp, $purchase->kind);
        $this->assertSame(BillingPaymentStatus::CheckoutCreated, $purchase->status);
        $this->assertSame('price_topup_5k', $purchase->stripe_price_id);
        $this->assertSame('5000.00', $purchase->credit_amount);
        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_invalid_package_and_guest_are_rejected(): void
    {
        [$user, $business] = $this->memberBusiness();

        $this->post(route('billing.checkout.top-up'), ['package_code' => 'credits_5k'])
            ->assertRedirect(route('sign-in'));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('billing.top-up'))
            ->post(route('billing.checkout.top-up'), ['package_code' => 'not_a_real_pack'])
            ->assertRedirect(route('billing.top-up'))
            ->assertSessionHas('error');

        $this->assertSame(0, BillingPaymentPurchase::query()->count());
    }

    public function test_invalid_webhook_signature_grants_no_credits(): void
    {
        $response = $this->call(
            'POST',
            route('integrations.stripe.webhook'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => 't=1,v1=invalid',
            ],
            json_encode(['id' => 'evt_bad', 'type' => 'checkout.session.completed'])
        );

        $response->assertStatus(400);
        $this->assertSame(0, BillingCreditAllocation::query()->count());
        $this->assertSame(0, BillingStripeWebhookEvent::query()->count());
    }

    public function test_verified_top_up_webhook_grants_credits_exactly_once(): void
    {
        [$user, $business] = $this->memberBusiness();
        $purchase = BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'initiated_by_user_id' => $user->id,
            'kind' => BillingPaymentKind::CreditTopUp,
            'package_code' => 'credits_5k',
            'status' => BillingPaymentStatus::CheckoutCreated,
            'amount' => '5000.00',
            'currency' => 'LKR',
            'credit_amount' => '5000.00',
            'stripe_price_id' => 'price_topup_5k',
            'stripe_checkout_session_id' => 'cs_test_paid_1',
            'idempotency_key' => 'topup_checkout:'.$business->id.':credits_5k:fixed',
            'checkout_created_at' => now(),
        ]);

        $event = $this->checkoutCompletedEvent(
            eventId: 'evt_topup_1',
            sessionId: 'cs_test_paid_1',
            purchaseId: $purchase->id,
            businessId: $business->id,
            amountTotal: 500000,
            mode: 'payment',
            paymentIntent: 'pi_test_1',
        );

        $processor = app(StripeWebhookProcessor::class);
        $first = $processor->process($event);
        $second = $processor->process($event);

        $this->assertSame('processed', $first['status']);
        $this->assertSame('duplicate', $second['status']);

        $purchase->refresh();
        $this->assertSame(BillingPaymentStatus::Fulfilled, $purchase->status);
        $this->assertNotNull($purchase->fulfilled_at);
        $this->assertSame(1, BillingCreditAllocation::query()->where('business_id', $business->id)->count());

        $balance = app(CreditAccountService::class)->balance($business, true);
        $this->assertSame('5000.00', $balance['spendable']);
    }

    public function test_browser_success_redirect_does_not_grant_credits(): void
    {
        [$user, $business] = $this->memberBusiness();
        BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'initiated_by_user_id' => $user->id,
            'kind' => BillingPaymentKind::CreditTopUp,
            'package_code' => 'credits_5k',
            'status' => BillingPaymentStatus::CheckoutCreated,
            'amount' => '5000.00',
            'currency' => 'LKR',
            'credit_amount' => '5000.00',
            'stripe_price_id' => 'price_topup_5k',
            'stripe_checkout_session_id' => 'cs_test_redirect',
            'idempotency_key' => 'topup_checkout:'.$business->id.':credits_5k:redirect',
            'checkout_created_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('billing.checkout.success', ['session_id' => 'cs_test_redirect']))
            ->assertOk()
            ->assertSee('does not grant credits', false)
            ->assertSee('checkout_created', false);

        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_subscription_webhook_activates_period_and_welcome_credits_once(): void
    {
        [$user, $business] = $this->memberBusiness();
        $purchase = BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'initiated_by_user_id' => $user->id,
            'kind' => BillingPaymentKind::Subscription,
            'package_code' => 'sellora_standard',
            'status' => BillingPaymentStatus::CheckoutCreated,
            'amount' => '2990.00',
            'currency' => 'LKR',
            'credit_amount' => null,
            'stripe_price_id' => 'price_sub_test',
            'stripe_checkout_session_id' => 'cs_test_sub_1',
            'idempotency_key' => 'sub_checkout:'.$business->id.':fixed',
            'checkout_created_at' => now(),
        ]);

        $event = $this->checkoutCompletedEvent(
            eventId: 'evt_sub_1',
            sessionId: 'cs_test_sub_1',
            purchaseId: $purchase->id,
            businessId: $business->id,
            amountTotal: 299000,
            mode: 'subscription',
            paymentIntent: null,
            subscriptionId: 'sub_test_1',
        );

        $processor = app(StripeWebhookProcessor::class);
        $processor->process($event);
        $processor->process($event);

        $purchase->refresh();
        $this->assertSame(BillingPaymentStatus::Fulfilled, $purchase->status);
        $this->assertSame(1, BillingSubscription::query()->where('business_id', $business->id)->count());
        $this->assertSame(
            BillingSubscriptionStatus::Active,
            BillingSubscription::query()->where('business_id', $business->id)->first()->status
        );
        $this->assertSame(1, BillingCreditAllocation::query()->where('business_id', $business->id)->count());
        $this->assertSame('2000.00', BillingCreditAllocation::query()->first()->original_amount);
    }

    public function test_cross_tenant_purchase_access_is_denied_on_success_page(): void
    {
        [$userA, $businessA] = $this->memberBusiness('Shop A', 'shop-a');
        [$userB, $businessB] = $this->memberBusiness('Shop B', 'shop-b');

        BillingPaymentPurchase::query()->create([
            'business_id' => $businessA->id,
            'initiated_by_user_id' => $userA->id,
            'kind' => BillingPaymentKind::CreditTopUp,
            'package_code' => 'credits_5k',
            'status' => BillingPaymentStatus::CheckoutCreated,
            'amount' => '5000.00',
            'currency' => 'LKR',
            'credit_amount' => '5000.00',
            'stripe_price_id' => 'price_topup_5k',
            'stripe_checkout_session_id' => 'cs_test_other_tenant',
            'idempotency_key' => 'topup_checkout:'.$businessA->id.':credits_5k:x',
            'checkout_created_at' => now(),
        ]);

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('billing.checkout.success', ['session_id' => 'cs_test_other_tenant']))
            ->assertOk()
            ->assertDontSee('cs_test_other_tenant', false);

        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_amount_mismatch_does_not_fulfill(): void
    {
        [$user, $business] = $this->memberBusiness();
        $purchase = BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'initiated_by_user_id' => $user->id,
            'kind' => BillingPaymentKind::CreditTopUp,
            'package_code' => 'credits_5k',
            'status' => BillingPaymentStatus::CheckoutCreated,
            'amount' => '5000.00',
            'currency' => 'LKR',
            'credit_amount' => '5000.00',
            'stripe_price_id' => 'price_topup_5k',
            'stripe_checkout_session_id' => 'cs_test_mismatch',
            'idempotency_key' => 'topup_checkout:'.$business->id.':credits_5k:mismatch',
            'checkout_created_at' => now(),
        ]);

        $event = $this->checkoutCompletedEvent(
            eventId: 'evt_mismatch',
            sessionId: 'cs_test_mismatch',
            purchaseId: $purchase->id,
            businessId: $business->id,
            amountTotal: 100,
            mode: 'payment',
            paymentIntent: 'pi_mismatch',
        );

        $this->expectException(BillingException::class);
        app(StripeWebhookProcessor::class)->process($event);
    }

    public function test_admin_stripe_health_page_hides_secrets(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.billing.stripe.health'))
            ->assertOk()
            ->assertSee('Stripe billing health', false)
            ->assertDontSee('sk_test_bizbot_dummy', false)
            ->assertDontSee('whsec_test_bizbot_secret', false)
            ->assertSee('sk_test', false);
    }

    public function test_construct_event_accepts_valid_signature(): void
    {
        $payload = json_encode([
            'id' => 'evt_signed',
            'object' => 'event',
            'type' => 'checkout.session.expired',
            'data' => ['object' => ['id' => 'cs_expired', 'object' => 'checkout.session']],
        ], JSON_THROW_ON_ERROR);

        $timestamp = time();
        $secret = (string) config('stripe.webhook_secret');
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        $header = 't='.$timestamp.',v1='.$signature;

        $event = app(StripeWebhookProcessor::class)->constructEvent($payload, $header);
        $this->assertSame('evt_signed', $event->id);
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business}
     */
    private function memberBusiness(string $name = 'Stripe Shop', string $slug = 'stripe-shop'): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::ROLE);

        return [$user, $business];
    }

    private function mockStripeCheckoutSession(string $sessionId, string $mode, string $url): void
    {
        $session = StripeSession::constructFrom([
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => $mode,
            'url' => $url,
        ]);

        $customer = Customer::constructFrom([
            'id' => 'cus_test_1',
            'object' => 'customer',
        ]);

        $sessions = new class($session)
        {
            public function __construct(private StripeSession $session) {}

            public function create(array $params = [], array $opts = []): StripeSession
            {
                return $this->session;
            }
        };

        $checkout = new class($sessions)
        {
            public function __construct(public object $sessions) {}
        };

        $customers = new class($customer)
        {
            public function __construct(private Customer $customer) {}

            public function create(array $params = [], array $opts = []): Customer
            {
                return $this->customer;
            }
        };

        $client = new class($checkout, $customers)
        {
            public function __construct(public object $checkout, public object $customers) {}
        };

        app(StripeClientFactory::class)->setClient($client);
    }

    private function checkoutCompletedEvent(
        string $eventId,
        string $sessionId,
        int $purchaseId,
        int $businessId,
        int $amountTotal,
        string $mode,
        ?string $paymentIntent,
        ?string $subscriptionId = null,
    ): Event {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'livemode' => false,
            'created' => time(),
            'data' => [
                'object' => [
                    'id' => $sessionId,
                    'object' => 'checkout.session',
                    'mode' => $mode,
                    'payment_status' => 'paid',
                    'currency' => 'lkr',
                    'amount_total' => $amountTotal,
                    'payment_intent' => $paymentIntent,
                    'subscription' => $subscriptionId,
                    'customer' => 'cus_test_1',
                    'client_reference_id' => (string) $purchaseId,
                    'metadata' => [
                        'bizbot_purchase_id' => (string) $purchaseId,
                        'bizbot_business_id' => (string) $businessId,
                    ],
                ],
            ],
        ]);
    }
}
