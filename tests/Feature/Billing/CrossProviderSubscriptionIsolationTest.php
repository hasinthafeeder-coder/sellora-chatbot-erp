<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\BillingPaymentKind;
use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingStripeWebhookEvent;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Services\StripeWebhookProcessor;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\Event;
use Tests\TestCase;

/**
 * Stripe subscription events must only touch periods funded by that exact Stripe
 * subscription — never PayHere or manual bank-transfer periods.
 */
class CrossProviderSubscriptionIsolationTest extends TestCase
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
            'sellora.billing.welcome_credit_amount' => '2000.00',
        ]);
    }

    public function test_stripe_deletion_does_not_cancel_current_payhere_period(): void
    {
        $business = $this->business();
        $this->stripePeriod($business, 'sub_old', CarbonImmutable::now('UTC')->subMonths(2));
        $payhere = $this->payHerePeriod($business, 'PH-1');

        $result = app(StripeWebhookProcessor::class)->process(
            $this->subscriptionEvent('evt_del_1', 'customer.subscription.deleted', 'sub_old', 'canceled')
        );

        $this->assertSame('ignored', $result['status']);
        $this->assertSame(BillingSubscriptionStatus::Active, $payhere->refresh()->status);
        $this->assertNull($payhere->cancelled_at);
        $this->assertSame('ignored', BillingStripeWebhookEvent::query()->sole()->processing_status);
    }

    public function test_stripe_past_due_does_not_touch_current_bank_transfer_period(): void
    {
        $business = $this->business();
        $this->stripePeriod($business, 'sub_old', CarbonImmutable::now('UTC')->subMonths(2));
        $bank = $this->bankTransferPeriod($business, 42);

        foreach (['past_due', 'unpaid', 'canceled'] as $i => $status) {
            app(StripeWebhookProcessor::class)->process(
                $this->subscriptionEvent('evt_upd_'.$i, 'customer.subscription.updated', 'sub_old', $status)
            );
        }

        $bank->refresh();
        $this->assertSame(BillingSubscriptionStatus::Active, $bank->status);
        $this->assertNull($bank->cancelled_at);
    }

    public function test_event_for_one_stripe_subscription_does_not_touch_another(): void
    {
        $business = $this->business();
        $this->stripePeriod($business, 'sub_A', CarbonImmutable::now('UTC')->subMonths(2));
        $periodB = $this->stripePeriod($business, 'sub_B', CarbonImmutable::now('UTC')->subDay());

        app(StripeWebhookProcessor::class)->process(
            $this->subscriptionEvent('evt_a_del', 'customer.subscription.deleted', 'sub_A', 'canceled')
        );
        $this->assertSame(BillingSubscriptionStatus::Active, $periodB->refresh()->status);

        app(StripeWebhookProcessor::class)->process(
            $this->subscriptionEvent('evt_b_del', 'customer.subscription.deleted', 'sub_B', 'canceled')
        );
        $this->assertSame(BillingSubscriptionStatus::Cancelled, $periodB->refresh()->status);
        $this->assertNotNull($periodB->cancelled_at);
    }

    public function test_stripe_status_events_still_apply_to_their_own_current_period(): void
    {
        $business = $this->business();
        $period = $this->stripePeriod($business, 'sub_own', CarbonImmutable::now('UTC')->subDay());

        $result = app(StripeWebhookProcessor::class)->process(
            $this->subscriptionEvent('evt_own_pd', 'customer.subscription.updated', 'sub_own', 'past_due')
        );

        $this->assertSame('processed', $result['status']);
        $this->assertSame(BillingSubscriptionStatus::PastDue, $period->refresh()->status);
    }

    public function test_stripe_status_event_applies_to_invoice_renewal_period_of_same_subscription(): void
    {
        $business = $this->business();
        $start = CarbonImmutable::now('UTC')->subMonth()->subDay()->startOfSecond();
        $this->stripePeriod($business, 'sub_renew', $start);

        app(StripeWebhookProcessor::class)->process($this->invoicePaidEvent(
            'evt_inv_1',
            'in_1',
            'sub_renew',
            $start->addMonthNoOverflow(),
            $start->addMonthsNoOverflow(2),
        ));

        $renewal = BillingSubscription::query()->where('idempotency_key', 'stripe_invoice:in_1')->sole();
        $this->assertSame('sub_renew', $renewal->metadata['stripe_subscription_id']);

        app(StripeWebhookProcessor::class)->process(
            $this->subscriptionEvent('evt_renew_del', 'customer.subscription.deleted', 'sub_renew', 'canceled')
        );

        $this->assertSame(BillingSubscriptionStatus::Cancelled, $renewal->refresh()->status);
    }

    public function test_stripe_renewal_never_overlaps_a_current_payhere_period(): void
    {
        $business = $this->business();
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $this->stripePeriod($business, 'sub_conflict', $now->subMonths(3));
        $payhere = $this->payHerePeriod($business, 'PH-CONFLICT');
        $payhereStart = CarbonImmutable::instance($payhere->current_period_starts_at)->utc();
        $payhereEnd = CarbonImmutable::instance($payhere->current_period_ends_at)->utc();

        // Invoice period fully inside the PayHere-paid month: must not be applied.
        try {
            app(StripeWebhookProcessor::class)->process($this->invoicePaidEvent(
                'evt_inv_inside',
                'in_inside',
                'sub_conflict',
                $payhereStart->addDay(),
                $payhereEnd->subDay(),
            ));
            $this->fail('A Stripe renewal overlapping a PayHere period must not be applied.');
        } catch (BillingException) {
        }

        $this->assertSame(0, BillingSubscription::query()->where('idempotency_key', 'stripe_invoice:in_inside')->count());
        $this->assertSame('failed', BillingStripeWebhookEvent::query()->where('stripe_event_id', 'evt_inv_inside')->value('processing_status'));

        // Invoice period extending past the PayHere end: chains after it, no overlap.
        app(StripeWebhookProcessor::class)->process($this->invoicePaidEvent(
            'evt_inv_after',
            'in_after',
            'sub_conflict',
            $payhereStart->addDay(),
            $payhereEnd->addMonth(),
        ));

        $chained = BillingSubscription::query()->where('idempotency_key', 'stripe_invoice:in_after')->sole();
        $this->assertTrue(CarbonImmutable::instance($chained->current_period_starts_at)->equalTo($payhereEnd));

        $payhere->refresh();
        $this->assertSame(BillingSubscriptionStatus::Active, $payhere->status);
        $this->assertTrue(CarbonImmutable::instance($payhere->current_period_starts_at)->equalTo($payhereStart));
        $this->assertTrue(CarbonImmutable::instance($payhere->current_period_ends_at)->equalTo($payhereEnd));
    }

    public function test_payhere_renewal_chains_after_bank_transfer_period_without_modifying_it(): void
    {
        $business = $this->business();
        $bank = $this->bankTransferPeriod($business, 7);
        $bankEnd = CarbonImmutable::instance($bank->current_period_ends_at)->utc();

        $payhere = $this->payHerePeriod($business, 'PH-AFTER-BANK');
        $replay = $this->payHerePeriod($business, 'PH-AFTER-BANK');

        $this->assertSame($payhere->id, $replay->id);
        $this->assertSame(SubscriptionBillingService::PERIOD_RULE_CONTINUED, $payhere->metadata['period_rule']);
        $this->assertTrue(CarbonImmutable::instance($payhere->current_period_starts_at)->equalTo($bankEnd));

        $bank->refresh();
        $this->assertSame(BillingSubscriptionStatus::Active, $bank->status);
        $this->assertTrue(CarbonImmutable::instance($bank->current_period_ends_at)->equalTo($bankEnd));
        $this->assertSame(2, BillingSubscription::query()->count());
    }

    private function business(): Business
    {
        $business = app(BusinessService::class)->create(['name' => 'Isolation Shop', 'slug' => 'isolation-'.uniqid()]);
        app(BusinessService::class)->addMembership($business, User::factory()->create(), 'member');

        return $business;
    }

    private function stripePeriod(Business $business, string $stripeSubscriptionId, CarbonImmutable $start): BillingSubscription
    {
        $purchase = BillingPaymentPurchase::query()->create([
            'business_id' => $business->id,
            'kind' => BillingPaymentKind::Subscription,
            'status' => BillingPaymentStatus::Fulfilled,
            'amount' => '2990.00',
            'currency' => 'LKR',
            'stripe_subscription_id' => $stripeSubscriptionId,
            'stripe_checkout_session_id' => 'cs_'.$stripeSubscriptionId,
            'idempotency_key' => 'sub_checkout:'.$stripeSubscriptionId,
        ]);

        $period = app(SubscriptionBillingService::class)->activatePaidPeriod(
            business: $business,
            idempotencyKey: 'stripe_purchase:'.$purchase->id,
            periodStartsAt: $start,
            periodEndsAt: $start->addMonthNoOverflow(),
            paymentReference: 'stripe_cs:cs_'.$stripeSubscriptionId,
        );

        $purchase->forceFill(['billing_subscription_id' => $period->id])->save();

        return $period;
    }

    private function payHerePeriod(Business $business, string $paymentId): BillingSubscription
    {
        return app(SubscriptionBillingService::class)->activateNextPaidPeriod(
            business: $business,
            idempotencyKey: 'payhere_payment:'.$paymentId,
            paidAmount: '2990.00',
            paidCurrency: 'LKR',
            paymentReference: 'payhere:'.$paymentId,
            paymentMethod: 'payhere_recurring',
            metadata: ['payhere_payment_id' => $paymentId],
        );
    }

    private function bankTransferPeriod(Business $business, int $enquiryId): BillingSubscription
    {
        return app(SubscriptionBillingService::class)->activateNextPaidPeriod(
            business: $business,
            idempotencyKey: 'manual_enquiry:'.$enquiryId,
            paidAmount: '2990.00',
            paidCurrency: 'LKR',
            paymentReference: 'manual_enquiry:ENQ-'.$enquiryId,
            paymentMethod: 'manual_bank_transfer',
        );
    }

    private function subscriptionEvent(string $eventId, string $type, string $subscriptionId, string $status): Event
    {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'livemode' => false,
            'created' => time(),
            'data' => ['object' => [
                'id' => $subscriptionId,
                'object' => 'subscription',
                'status' => $status,
            ]],
        ]);
    }

    private function invoicePaidEvent(
        string $eventId,
        string $invoiceId,
        string $subscriptionId,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
    ): Event {
        return Event::constructFrom([
            'id' => $eventId,
            'object' => 'event',
            'type' => 'invoice.paid',
            'livemode' => false,
            'created' => time(),
            'data' => ['object' => [
                'id' => $invoiceId,
                'object' => 'invoice',
                'billing_reason' => 'subscription_cycle',
                'subscription' => $subscriptionId,
                'lines' => [
                    'object' => 'list',
                    'data' => [[
                        'object' => 'line_item',
                        'period' => [
                            'start' => $periodStart->getTimestamp(),
                            'end' => $periodEnd->getTimestamp(),
                        ],
                    ]],
                ],
            ]],
        ]);
    }
}
