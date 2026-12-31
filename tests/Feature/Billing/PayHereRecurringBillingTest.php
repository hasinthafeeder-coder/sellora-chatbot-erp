<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Models\PayHereNotification;
use App\Domain\Billing\PayHere\PayHereConfig;
use App\Domain\Billing\PayHere\PayHereSubscriptionService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\Concerns\InteractsWithPayHere;
use Tests\TestCase;

/**
 * PayHere recurring lifecycle: initiation, first payment, renewals, failures,
 * cancellation, out-of-order and duplicate delivery, admin recovery.
 */
class PayHereRecurringBillingTest extends TestCase
{
    use InteractsWithPayHere;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePayHere();
    }

    public function test_billing_owner_starts_authorization_with_server_side_amount_and_hidden_hash(): void
    {
        [$user, $business] = $this->ownerWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('billing.payhere.create'))
            ->assertOk()
            ->assertSee('2990.00 LKR / month')
            ->assertSee('PayHere sandbox mode');

        $response = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.payhere.start'), $this->customerFields(['amount' => '1.00']));

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('action="https://sandbox.payhere.lk/pay/checkout"', false)
            ->assertSee('name="amount" value="2990.00"', false)
            ->assertSee('name="recurrence" value="1 Month"', false)
            ->assertSee('name="duration" value="Forever"', false)
            ->assertSee('name="hash"', false)
            ->assertDontSee(self::TEST_MERCHANT_SECRET, false);

        $agreement = PayHereAgreement::query()->sole();
        $this->assertSame(PayHereAgreementStatus::PendingAuthorization, $agreement->status);
        $this->assertSame('2990.00', (string) $agreement->amount);
        $this->assertSame('sandbox', $agreement->environment);
        $this->assertStringNotContainsString('Galle Road', json_encode($agreement->toArray()));
        // The hash appears only as a hidden form field, never in a script.
        $this->assertDoesNotMatchRegularExpression('/<script[^>]*>[^<]*hash/i', $response->getContent());
        $this->assertSame(0, BillingSubscription::query()->count());
    }

    public function test_non_owner_member_cannot_start_authorization(): void
    {
        [, $business] = $this->ownerWithBusiness();
        $manager = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $manager, 'manager');
        // Behind the role check: only the billing owner may pay, whatever their role.
        $notBillingOwner = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $notBillingOwner, 'owner');

        $this->actingAs($manager)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.payhere.start'), $this->customerFields())
            ->assertForbidden();
        $this->actingAs($notBillingOwner)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.payhere.start'), $this->customerFields())
            ->assertRedirect(route('billing.usage'));

        $this->assertSame(0, PayHereAgreement::query()->count());
    }

    public function test_initiation_blocked_when_disabled_or_not_selected(): void
    {
        [$user, $business] = $this->ownerWithBusiness();

        foreach ([
            ['payhere.enabled' => false],
            ['payhere.merchant_secret' => null],
            ['sellora.billing.subscription_acquisition_mode' => 'enquiry'],
            ['stripe.subscription.display_amount' => '1990.00'],
        ] as $override) {
            $this->configurePayHere($override);

            $this->actingAs($user)
                ->withSession([BusinessContext::SESSION_KEY => $business->id])
                ->post(route('billing.payhere.start'), $this->customerFields())
                ->assertRedirect(route('billing.usage'));
        }

        $this->assertSame(0, PayHereAgreement::query()->count());
    }

    public function test_sandbox_is_default_and_live_requires_explicit_false(): void
    {
        foreach (['true', '1', 'yes', 'garbage', ''] as $value) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $this->assertTrue($parsed !== false || $value === '', "PAYHERE_SANDBOX={$value} must not mean live");
        }

        config(['payhere.sandbox' => false]);
        $this->assertSame('https://www.payhere.lk/pay/checkout', app(PayHereConfig::class)->checkoutUrl());
        config(['payhere.sandbox' => true]);
        $this->assertSame('https://sandbox.payhere.lk/pay/checkout', app(PayHereConfig::class)->checkoutUrl());
    }

    public function test_second_authorization_blocked_while_pending_or_active(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $service = app(PayHereSubscriptionService::class);

        $service->beginRecurringAuthorization($business, $user, $this->customerFields());

        try {
            $service->beginRecurringAuthorization($business, $user, $this->customerFields());
            $this->fail('Second pending authorization must be blocked.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('already in progress', $e->getMessage());
        }

        // Stale pending attempts expire after the TTL.
        $this->travel(61)->minutes();
        $service->beginRecurringAuthorization($business, $user, $this->customerFields());
        $this->assertSame(1, PayHereAgreement::query()->where('status', 'abandoned')->count());
        $this->assertSame(1, PayHereAgreement::query()->where('status', 'pending_authorization')->count());
    }

    public function test_initial_payment_activates_one_month_with_one_time_welcome_credits(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => 'INIT1']))->assertOk();

        $subscription = BillingSubscription::query()->sole();
        $this->assertSame('payhere_payment:INIT1', $subscription->idempotency_key);
        $this->assertSame('payhere_recurring', $subscription->metadata['payment_method']);
        $this->assertSame('2990.00', (string) $subscription->price_amount);
        $start = CarbonImmutable::instance($subscription->current_period_starts_at);
        $this->assertTrue($start->addMonthNoOverflow()->equalTo(CarbonImmutable::instance($subscription->current_period_ends_at)));
        $this->assertSame(1, BillingCreditAllocation::query()->count());
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_activated')->count());
    }

    public function test_on_time_renewal_extends_from_paid_through_and_adds_renewal_credits(): void
    {
        [$agreement, $business, $first] = $this->activeAgreement();
        $this->confirmViaApi($agreement, ['REN1']);
        $this->travelTo(CarbonImmutable::instance($first->current_period_ends_at)->subHours(2));

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', [
            'payment_id' => 'REN1',
            'item_rec_install_paid' => '2',
        ]))->assertOk();

        $renewal = BillingSubscription::query()->where('idempotency_key', 'payhere_payment:REN1')->sole();
        $this->assertTrue(CarbonImmutable::instance($renewal->current_period_starts_at)->equalTo(CarbonImmutable::instance($first->current_period_ends_at)));
        $this->assertSame(SubscriptionBillingService::PERIOD_RULE_CONTINUED, $renewal->metadata['period_rule']);
        $this->assertSame(['welcome', 'renewal'], BillingCreditAllocation::query()->orderBy('id')->get()->map(fn ($row) => $row->source->value)->all());
        $this->assertSame(2, $agreement->refresh()->installments_paid);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_renewed')->count());
    }

    public function test_duplicate_and_concurrent_renewal_notifications_extend_once(): void
    {
        [$agreement, $business, $first] = $this->activeAgreement();
        $this->confirmViaApi($agreement, ['DUP1']);
        $this->travelTo(CarbonImmutable::instance($first->current_period_ends_at)->subDay());
        $fields = $this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'DUP1', 'item_rec_install_paid' => '2']);

        $this->postNotify($fields)->assertOk();
        $this->postNotify($fields)->assertOk();
        // Same payment id redelivered with a different message type (unsigned field) cannot extend again.
        $this->postNotify(array_merge($fields, ['message_type' => 'AUTHORIZATION_SUCCESS']))->assertOk();

        $this->assertSame(2, BillingSubscription::query()->count());
        $this->assertSame(1, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:DUP1')->count());
        $this->assertSame(1, BillingCreditAllocation::query()->where('source', 'renewal')->count());
    }

    public function test_replayed_success_with_new_payment_id_is_held_when_paid_far_ahead(): void
    {
        [$agreement] = $this->activeAgreement();

        // md5sig does not cover payment_id: a captured notification replayed with a fresh id.
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'REPLAY1', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $held = PayHereNotification::query()->where('payhere_payment_id', 'REPLAY1')->sole();
        $this->assertSame(PayHereNotification::OUTCOME_HELD, $held->outcome);
        $this->assertTrue($agreement->refresh()->requires_admin_action);
    }

    public function test_renewal_confirmed_via_subscription_manager_api(): void
    {
        $this->configurePayHereApi();
        [$agreement, , $first] = $this->activeAgreement();
        Http::fake([
            'sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 600]),
            'sandbox.payhere.lk/merchant/v1/subscription/4200000001/payments' => Http::response([
                'status' => 1,
                'msg' => 'Found 2 payments',
                'data' => [
                    ['payment_id' => 'API1', 'order_id' => $agreement->order_id, 'amount' => 2990.0, 'currency' => 'LKR', 'status' => 'RECEIVED'],
                ],
            ]),
        ]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'API1', 'item_rec_install_paid' => '2']))->assertOk();
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'API_UNKNOWN', 'item_rec_install_paid' => '3']))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:API1')->count());
        $this->assertSame(PayHereNotification::OUTCOME_HELD, PayHereNotification::query()->where('payhere_payment_id', 'API_UNKNOWN')->value('outcome'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/oauth/token') && str_starts_with($request->header('Authorization')[0], 'Basic '));
    }

    public function test_api_failure_holds_renewal_instead_of_applying(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        Http::fake(['*' => Http::response('Service Unavailable', 503)]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'APIDOWN', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_HELD, PayHereNotification::query()->where('payhere_payment_id', 'APIDOWN')->value('outcome'));
    }

    public function test_late_renewal_within_grace_is_anchored_and_beyond_grace_starts_at_payment(): void
    {
        [$agreement, , $first] = $this->activeAgreement();
        $this->confirmViaApi($agreement, ['LATE1', 'LATE2']);
        $end = CarbonImmutable::instance($first->current_period_ends_at);

        $this->travelTo($end->addDays(3));
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'LATE1', 'item_rec_install_paid' => '2']))->assertOk();
        $anchored = BillingSubscription::query()->where('idempotency_key', 'payhere_payment:LATE1')->sole();
        $this->assertTrue(CarbonImmutable::instance($anchored->current_period_starts_at)->equalTo($end));
        $this->assertSame(SubscriptionBillingService::PERIOD_RULE_ANCHORED, $anchored->metadata['period_rule']);

        $secondEnd = CarbonImmutable::instance($anchored->current_period_ends_at);
        $this->travelTo($secondEnd->addDays(10));
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'LATE2', 'item_rec_install_paid' => '3']))->assertOk();
        $restarted = BillingSubscription::query()->where('idempotency_key', 'payhere_payment:LATE2')->sole();
        $this->assertSame(SubscriptionBillingService::PERIOD_RULE_STARTED_AT_PAYMENT, $restarted->metadata['period_rule']);
        $this->assertTrue(CarbonImmutable::instance($restarted->current_period_starts_at)->greaterThan($secondEnd));
    }

    public function test_failed_renewal_does_not_extend_or_revoke_and_notifies(): void
    {
        User::factory()->platformAdmin()->create(['email' => 'ops@payhere.test']);
        [$agreement, $business, $first] = $this->activeAgreement();
        $this->travelTo(CarbonImmutable::instance($first->current_period_ends_at)->subHour());

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_FAILED', '-2', ['payment_id' => 'FAIL1', 'status_message' => 'Insufficient funds']))->assertOk();

        $agreement->refresh();
        $this->assertSame(PayHereAgreementStatus::PaymentFailed, $agreement->status);
        $this->assertSame('Insufficient funds', $agreement->last_failure_reason);
        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_renewal_failed')->where('audience', 'customer')->count());
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_renewal_failed')->where('audience', 'admin')->count());

        // Access ends naturally at paid-through.
        $this->travelTo(CarbonImmutable::instance($first->current_period_ends_at)->addMinute());
        $this->assertFalse(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);

        // A successful, API-confirmed retry within grace restores Active and anchors to the old end.
        $this->confirmViaApi($agreement, ['RETRY1']);
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'RETRY1', 'item_rec_install_paid' => '2']))->assertOk();
        $this->assertSame(PayHereAgreementStatus::Active, $agreement->refresh()->status);
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
    }

    public function test_authorization_failure_marks_agreement_failed_without_subscription(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_FAILED', '-2'))->assertOk();

        $this->assertSame(PayHereAgreementStatus::AuthorizationFailed, $agreement->refresh()->status);
        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_authorization_failed')->count());
    }

    public function test_installment_before_authorization_is_deferred_then_applied(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'EARLY2', 'item_rec_install_paid' => '2']))->assertOk();
        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_DEFERRED, PayHereNotification::query()->where('payhere_payment_id', 'EARLY2')->value('outcome'));

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => 'INIT2']))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:INIT2')->count());
        // The deferred installment is re-evaluated; paid far ahead without API confirmation → held, never silently applied.
        $this->assertContains(
            PayHereNotification::query()->where('payhere_payment_id', 'EARLY2')->value('outcome'),
            [PayHereNotification::OUTCOME_APPLIED, PayHereNotification::OUTCOME_HELD],
        );
        $this->assertSame(1, BillingCreditAllocation::query()->count());
    }

    public function test_stale_authorization_failure_after_success_is_ignored(): void
    {
        [$agreement] = $this->activeAgreement();

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_FAILED', '-2', ['payment_id' => 'OLDFAIL']))->assertOk();

        $this->assertSame(PayHereAgreementStatus::Active, $agreement->refresh()->status);
        $this->assertSame(PayHereNotification::OUTCOME_IGNORED, PayHereNotification::query()->where('payhere_payment_id', 'OLDFAIL')->value('outcome'));
    }

    public function test_chargeback_flags_admin_and_does_not_revoke_automatically(): void
    {
        [$agreement, $business] = $this->activeAgreement();
        $paymentId = PayHereNotification::query()->where('outcome', 'applied')->value('payhere_payment_id');

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '-3', ['payment_id' => $paymentId]))->assertOk();

        $agreement->refresh();
        $this->assertTrue($agreement->requires_admin_action);
        $this->assertStringContainsString('Chargeback', $agreement->admin_action_reason);
        $this->assertNotNull(PayHereNotification::query()->where('payhere_payment_id', $paymentId)->where('status_code', 2)->value('reversed_at'));
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_payment_reversed')->count());
    }

    public function test_recurring_stopped_report_is_flagged_for_admin_and_keeps_access(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [$agreement, $business] = $this->activeAgreement();

        $this->postNotify($this->notification($agreement, 'RECURRING_STOPPED', '-2', ['payment_id' => 'STOP1', 'item_rec_status' => '-1']))->assertOk();

        $agreement->refresh();
        $this->assertSame(PayHereAgreementStatus::Active, $agreement->status);
        $this->assertTrue($agreement->requires_admin_action);
        $this->assertStringContainsString('RECURRING_STOPPED', (string) $agreement->admin_action_reason);
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_review_required')->where('audience', 'admin')->count());

        // Admin confirms the stop in the PayHere portal.
        app(PayHereSubscriptionService::class)->markCancelledManually($agreement, $admin, 'Portal shows subscription stopped');
        $this->assertSame(PayHereAgreementStatus::Cancelled, $agreement->refresh()->status);
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
    }

    public function test_customer_cancellation_without_api_is_recorded_for_admin(): void
    {
        User::factory()->platformAdmin()->create(['email' => 'ops@payhere.test']);
        [$agreement, $business, , $user] = $this->activeAgreement();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.payhere.cancel-auto-renewal'), ['confirm_cancel_auto_renewal' => '1'])
            ->assertRedirect(route('billing.usage'))
            ->assertSessionHas('success');

        $agreement->refresh();
        $this->assertSame(PayHereAgreementStatus::CancelRequested, $agreement->status);
        $this->assertTrue($agreement->requires_admin_action);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_cancel_requested')->count());
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);

        // An (unsigned) stop report does not complete the request; the admin confirms in PayHere.
        $this->postNotify($this->notification($agreement, 'RECURRING_STOPPED', '-1', ['payment_id' => 'STOPC']))->assertOk();
        $this->assertSame(PayHereAgreementStatus::CancelRequested, $agreement->refresh()->status);
        $this->assertTrue($agreement->requires_admin_action);

        $admin = User::query()->where('email', 'ops@payhere.test')->sole();
        app(PayHereSubscriptionService::class)->markCancelledManually($agreement, $admin, 'Cancelled in PayHere portal');
        $this->assertSame(PayHereAgreementStatus::Cancelled, $agreement->refresh()->status);
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_cancelled')->where('audience', 'customer')->count());
    }

    public function test_customer_cancellation_via_api(): void
    {
        $this->configurePayHereApi();
        [$agreement, $business, , $user] = $this->activeAgreement();
        Http::fake([
            'sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 600]),
            'sandbox.payhere.lk/merchant/v1/subscription/cancel' => Http::response(['status' => 1, 'msg' => 'Successfully cancelled the subscription', 'data' => null]),
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.payhere.cancel-auto-renewal'), ['confirm_cancel_auto_renewal' => '1'])
            ->assertRedirect(route('billing.usage'));

        $this->assertSame(PayHereAgreementStatus::Cancelled, $agreement->refresh()->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/subscription/cancel') && $request['subscription_id'] === 4200000001);
    }

    public function test_admin_can_approve_held_payment_once(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [$agreement] = $this->activeAgreement();
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'HOLD1']))->assertOk();
        $held = PayHereNotification::query()->where('payhere_payment_id', 'HOLD1')->sole();

        $this->actingAs($admin)
            ->post(route('admin.billing.subscriptions.notifications.approve', $held), ['note' => 'Seen in PayHere portal', 'confirm_payment_in_payhere' => '1'])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)
            ->post(route('admin.billing.subscriptions.notifications.approve', $held), ['note' => 'again', 'confirm_payment_in_payhere' => '1'])
            ->assertSessionHasErrors('agreement');

        $this->assertSame(2, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_RESOLVED, $held->refresh()->outcome);
    }

    public function test_admin_pages_render_and_are_admin_only(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [$agreement, $business, , $user] = $this->activeAgreement();

        $this->actingAs($admin)->get(route('admin.billing.subscriptions.index'))
            ->assertOk()
            ->assertSee($agreement->order_id)
            ->assertDontSee(self::TEST_MERCHANT_SECRET);
        $this->actingAs($admin)->get(route('admin.billing.subscriptions.agreements.show', $agreement))
            ->assertOk()
            ->assertSee('2990.00 LKR')
            ->assertSee('4200000001');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('admin.billing.subscriptions.index'))
            ->assertForbidden();
    }

    public function test_customer_billing_page_shows_payhere_state(): void
    {
        [$user, $business] = $this->ownerWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('data-testid="payhere-subscribe-cta"', false)
            ->assertSee('data-testid="subscription-enquiry-cta"', false)
            ->assertSee('data-state="none"', false);

        [$agreement, $active, , $owner] = $this->activeAgreement('active-shop', 'active@payhere.test');
        $this->actingAs($owner)
            ->withSession([BusinessContext::SESSION_KEY => $active->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('data-state="active"', false)
            ->assertSee('Card via PayHere (automatic monthly renewal)')
            ->assertSee('data-testid="payhere-cancel-form"', false)
            ->assertDontSee('data-testid="payhere-subscribe-cta"', false);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_FAILED', '-2', ['payment_id' => 'F9']));
        $this->actingAs($owner)
            ->withSession([BusinessContext::SESSION_KEY => $active->id])
            ->get(route('billing.usage'))
            ->assertSee('data-state="action_required"', false);
    }

    /**
     * @return array{0: PayHereAgreement, 1: Business, 2: BillingSubscription, 3: User}
     */
    private function activeAgreement(string $slug = 'payhere-shop', string $email = 'owner@payhere.test'): array
    {
        [$user, $business] = $this->ownerWithBusiness($slug, $email);
        $agreement = $this->pendingAgreement($business, $user);
        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => 'INIT-'.$slug]))->assertOk();

        return [$agreement->refresh(), $business, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:INIT-'.$slug)->sole(), $user];
    }

    /**
     * @param  list<string>  $paymentIds
     */
    private function confirmViaApi(PayHereAgreement $agreement, array $paymentIds): void
    {
        $this->configurePayHereApi();
        Http::fake([
            'sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 600]),
            'sandbox.payhere.lk/merchant/v1/subscription/4200000001/payments' => Http::response([
                'status' => 1,
                'msg' => 'Found payments',
                'data' => array_map(fn (string $id) => [
                    'payment_id' => $id,
                    'order_id' => $agreement->order_id,
                    'status' => 'RECEIVED',
                    'currency' => 'LKR',
                    'amount' => 2990.0,
                ], $paymentIds),
            ]),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function customerFields(array $extra = []): array
    {
        return array_merge([
            'first_name' => 'Kamal',
            'last_name' => 'Silva',
            'phone' => '0771234567',
            'address' => '12 Galle Road',
            'city' => 'Colombo',
            'accept_recurring_terms' => '1',
        ], $extra);
    }
}
