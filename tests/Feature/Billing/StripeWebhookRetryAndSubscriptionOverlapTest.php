<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\BillingPaymentKind;
use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingStripeWebhookEvent;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\StripeCheckoutService;
use App\Domain\Billing\Services\StripeClientFactory;
use App\Domain\Billing\Services\StripeWebhookProcessor;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session as StripeSession;
use Stripe\Customer;
use Stripe\Event;
use Tests\TestCase;

/**
 * Phase 0A fixes A (webhook retry/idempotency) and B (period overlap / duplicate checkout).
 */
class StripeWebhookRetryAndSubscriptionOverlapTest extends TestCase
{
    use RefreshDatabase;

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
            'sellora.billing.payment_topup_enabled' => true,
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'stripe.webhook_stale_claim_seconds' => 600,
        ]);
    }

    public function test_failed_webhook_is_retried_and_fulfils_exactly_once(): void
    {
        [$user, $business] = $this->memberBusiness();
        $purchase = $this->topUpPurchase($user, $business, amount: '5000.00');
        $event = $this->checkoutCompletedEvent('evt_retry_1', 'cs_retry_1', $purchase->id, $business->id, 100);

        $processor = app(StripeWebhookProcessor::class);

        try {
            $processor->process($event);
            $this->fail('Mismatched amount must fail.');
        } catch (BillingException) {
        }

        $record = BillingStripeWebhookEvent::query()->where('stripe_event_id', 'evt_retry_1')->sole();
        $this->assertSame('failed', $record->processing_status);
        $this->assertSame(0, BillingCreditAllocation::query()->count());

        // Root cause fixed locally; Stripe redelivers the same event id.
        $purchase->forceFill(['amount' => '1.00'])->save();

        $retry = $processor->process($event);
        $this->assertSame('processed', $retry['status']);

        $replay = $processor->process($event);
        $this->assertSame('duplicate', $replay['status']);

        $record->refresh();
        $this->assertSame('processed', $record->processing_status);
        $this->assertSame(2, $record->payload_summary['attempts']);
        $this->assertSame(BillingPaymentStatus::Fulfilled, $purchase->refresh()->status);
        $this->assertSame(1, BillingCreditAllocation::query()->count());
    }

    public function test_concurrent_delivery_of_in_progress_event_is_not_reprocessed(): void
    {
        [$user, $business] = $this->memberBusiness();
        $purchase = $this->topUpPurchase($user, $business);
        BillingStripeWebhookEvent::query()->create([
            'stripe_event_id' => 'evt_busy',
            'type' => 'checkout.session.completed',
            'processing_status' => 'received',
            'payload_summary' => ['attempts' => 1],
            'received_at' => now()->utc(),
        ]);

        $result = app(StripeWebhookProcessor::class)->process(
            $this->checkoutCompletedEvent('evt_busy', 'cs_busy', $purchase->id, $business->id, 500000)
        );

        $this->assertSame('in_progress', $result['status']);
        $this->assertSame(BillingPaymentStatus::CheckoutCreated, $purchase->refresh()->status);
        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_in_progress_webhook_returns_retryable_http_status(): void
    {
        BillingStripeWebhookEvent::query()->create([
            'stripe_event_id' => 'evt_http_busy',
            'type' => 'checkout.session.expired',
            'processing_status' => 'received',
            'payload_summary' => ['attempts' => 1],
            'received_at' => now()->utc(),
        ]);

        $payload = json_encode([
            'id' => 'evt_http_busy',
            'object' => 'event',
            'type' => 'checkout.session.expired',
            'data' => ['object' => ['id' => 'cs_x', 'object' => 'checkout.session']],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_test_bizbot_secret');

        $this->call('POST', route('integrations.stripe.webhook'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $payload)->assertStatus(409);
    }

    public function test_stale_received_claim_is_reclaimed_after_worker_crash(): void
    {
        [$user, $business] = $this->memberBusiness();
        $purchase = $this->topUpPurchase($user, $business);
        $record = BillingStripeWebhookEvent::query()->create([
            'stripe_event_id' => 'evt_stale',
            'type' => 'checkout.session.completed',
            'processing_status' => 'received',
            'payload_summary' => ['attempts' => 1],
            'received_at' => now()->utc()->subHour(),
        ]);
        DB::table('billing_stripe_webhook_events')->where('id', $record->id)->update(['updated_at' => now()->utc()->subMinutes(30)]);

        $result = app(StripeWebhookProcessor::class)->process(
            $this->checkoutCompletedEvent('evt_stale', 'cs_stale', $purchase->id, $business->id, 500000)
        );

        $this->assertSame('processed', $result['status']);
        $this->assertSame(1, BillingCreditAllocation::query()->count());
        $this->assertSame(1, BillingStripeWebhookEvent::query()->count());
    }

    public function test_renewal_continues_from_current_period_instead_of_overlapping(): void
    {
        [, $business] = $this->memberBusiness();
        $subscriptions = app(SubscriptionBillingService::class);
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $currentEnd = $now->addHours(2);

        $subscriptions->activatePaidPeriod($business, 'period-1', $now->subMonth(), $currentEnd, null, 'stripe_cs:1');

        // Renewal invoice boundary is slightly earlier than our stored end.
        $renewalStart = $now->addHour();
        $renewalEnd = $renewalStart->addMonth();

        try {
            $subscriptions->activatePaidPeriod($business, 'period-2-strict', $renewalStart, $renewalEnd, null, 'stripe_inv:x');
            $this->fail('Overlapping periods without continuation must be rejected.');
        } catch (BillingException) {
        }

        $renewal = $subscriptions->activatePaidPeriod(
            $business,
            'period-2',
            $renewalStart,
            $renewalEnd,
            null,
            'stripe_inv:2',
            continueFromCurrentPeriod: true,
        );

        $this->assertTrue(CarbonImmutable::instance($renewal->current_period_starts_at)->equalTo($currentEnd));
        $this->assertTrue(CarbonImmutable::instance($renewal->current_period_ends_at)->equalTo($renewalEnd));
        $this->assertSame(2, BillingSubscription::query()->count());
        $this->assertSame(['welcome', 'renewal'], BillingCreditAllocation::query()->orderBy('id')->get()->map(fn ($row) => $row->source->value)->all());
    }

    public function test_activation_locks_billing_owner_inside_transaction(): void
    {
        [, $business] = $this->memberBusiness();

        $owners = new class extends BillingOwnerService
        {
            public int $locks = 0;

            public int $transactionLevelAtLock = 0;

            public function lockForUpdate(BillingOwner $owner): BillingOwner
            {
                $this->locks++;
                $this->transactionLevelAtLock = DB::transactionLevel();

                return parent::lockForUpdate($owner);
            }
        };
        $this->app->instance(BillingOwnerService::class, $owners);
        $this->app->forgetInstance(SubscriptionBillingService::class);

        $baselineLevel = DB::transactionLevel();
        $now = CarbonImmutable::now('UTC');
        app(SubscriptionBillingService::class)->activatePaidPeriod($business, 'locked-1', $now, $now->addMonth());

        $this->assertSame(1, $owners->locks);
        $this->assertGreaterThan($baselineLevel, $owners->transactionLevelAtLock);
    }

    public function test_second_subscription_checkout_is_blocked_while_one_is_open(): void
    {
        [$user, $business] = $this->memberBusiness();
        $this->mockStripeCheckoutSession('cs_first');

        app(StripeCheckoutService::class)->beginSubscriptionCheckout($business, $user);
        $this->assertSame(1, BillingPaymentPurchase::query()->where('kind', BillingPaymentKind::Subscription)->count());

        try {
            app(StripeCheckoutService::class)->beginSubscriptionCheckout($business, $user);
            $this->fail('A second live subscription checkout must be blocked.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('already in progress', $e->getMessage());
        }

        // An abandoned checkout older than the session TTL no longer blocks.
        BillingPaymentPurchase::query()->update(['created_at' => now()->utc()->subHours(30)]);
        $this->mockStripeCheckoutSession('cs_second');
        app(StripeCheckoutService::class)->beginSubscriptionCheckout($business, $user);
        $this->assertSame(2, BillingPaymentPurchase::query()->where('kind', BillingPaymentKind::Subscription)->count());
    }

    private function topUpPurchase(User $user, Business $business, string $amount = '5000.00'): BillingPaymentPurchase
    {
        return BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'initiated_by_user_id' => $user->id,
            'kind' => BillingPaymentKind::CreditTopUp,
            'package_code' => 'credits_5k',
            'status' => BillingPaymentStatus::CheckoutCreated,
            'amount' => $amount,
            'currency' => 'LKR',
            'credit_amount' => '5000.00',
            'stripe_price_id' => 'price_topup_5k',
            'stripe_checkout_session_id' => null,
            'idempotency_key' => 'topup_checkout:'.$business->id.':'.uniqid(),
            'checkout_created_at' => now(),
        ]);
    }

    private function checkoutCompletedEvent(string $eventId, string $sessionId, int $purchaseId, int $businessId, int $amountTotal): Event
    {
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
                    'mode' => 'payment',
                    'payment_status' => 'paid',
                    'currency' => 'lkr',
                    'amount_total' => $amountTotal,
                    'payment_intent' => 'pi_'.$eventId,
                    'subscription' => null,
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

    private function mockStripeCheckoutSession(string $sessionId): void
    {
        $session = StripeSession::constructFrom([
            'id' => $sessionId,
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'url' => 'https://checkout.stripe.test/'.$sessionId,
        ]);
        $customer = Customer::constructFrom(['id' => 'cus_test_1', 'object' => 'customer']);

        $sessions = new class($session)
        {
            public function __construct(private StripeSession $session) {}

            public function create(array $params = [], array $opts = []): StripeSession
            {
                return $this->session;
            }
        };
        $customers = new class($customer)
        {
            public function __construct(private Customer $customer) {}

            public function create(array $params = [], array $opts = []): Customer
            {
                return $this->customer;
            }
        };
        $checkout = new class($sessions)
        {
            public function __construct(public object $sessions) {}
        };
        $client = new class($checkout, $customers)
        {
            public function __construct(public object $checkout, public object $customers) {}
        };

        app(StripeClientFactory::class)->setClient($client);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberBusiness(): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => 'Retry Shop', 'slug' => 'retry-shop']);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return [$user, $business];
    }
}
