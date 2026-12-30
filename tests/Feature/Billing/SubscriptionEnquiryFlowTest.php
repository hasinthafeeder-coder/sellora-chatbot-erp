<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Enums\SubscriptionEnquiryStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Billing\Models\SubscriptionEnquiryEvent;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * Enquiry-based subscription acquisition with manual bank-transfer verification.
 * Runs with Stripe unconfigured unless a test explicitly opts into legacy checkout.
 */
class SubscriptionEnquiryFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE = 'member';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'stripe.enabled' => false,
            'stripe.secret' => null,
            'stripe.webhook_secret' => null,
            'stripe.subscription.enabled' => false,
            'stripe.subscription.stripe_price_id' => null,
            'stripe.subscription.plan_code' => 'sellora_standard',
            'stripe.subscription.display_amount' => '2990.00',
            'stripe.subscription.welcome_credits' => '2000.00',
            'sellora.billing.subscription_plan_code' => 'sellora_standard',
            'sellora.billing.subscription_price_lkr' => '2990.00',
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.subscription_acquisition_mode' => 'enquiry',
        ]);
    }

    public function test_pricing_page_offers_enquiry_cta_without_stripe_keys(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Enquire about this plan')
            ->assertSee(route('subscription-enquiries.create', ['plan' => 'sellora_standard']), false)
            ->assertDontSee('Self-serve Stripe Checkout');

        $this->get(route('subscription-enquiries.create', ['plan' => 'sellora_standard']))
            ->assertOk()
            ->assertSee('Enquire about this plan')
            ->assertSee('value="sellora_standard" selected', false)
            ->assertDontSee('stripe.com', false);
    }

    public function test_guest_can_submit_enquiry_with_server_side_price_snapshot(): void
    {
        $response = $this->post(route('subscription-enquiries.store'), $this->payload([
            // Client-supplied commercial fields must be ignored.
            'quoted_amount' => '1.00',
            'status' => 'approved',
        ]));

        $response->assertRedirect(route('subscription-enquiries.thanks'));

        $enquiry = SubscriptionEnquiry::query()->sole();
        $this->assertSame(SubscriptionEnquiryStatus::New, $enquiry->status);
        $this->assertSame('sellora_standard', $enquiry->plan_code);
        $this->assertSame('2990.00', (string) $enquiry->quoted_amount);
        $this->assertSame('LKR', $enquiry->currency);
        $this->assertSame('owner@example.test', $enquiry->email);
        $this->assertNull($enquiry->submitted_by_user_id);
        $this->assertNull($enquiry->business_id);
        $this->assertNull($enquiry->payment_verified_at);
        $this->assertMatchesRegularExpression('/^ENQ-[A-Z0-9]{8}$/', $enquiry->reference);
        $this->assertSame(1, SubscriptionEnquiryEvent::query()->where('event_type', 'submitted')->count());

        $this->get(route('subscription-enquiries.thanks'))
            ->assertOk()
            ->assertSee($enquiry->reference);

        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(0, BillingCreditAllocation::query()->count());
        $this->assertSame(0, BillingPaymentPurchase::query()->count());
    }

    public function test_invalid_plan_is_rejected_server_side(): void
    {
        $this->from(route('subscription-enquiries.create'))
            ->post(route('subscription-enquiries.store'), $this->payload(['plan_code' => 'enterprise_unlimited']))
            ->assertRedirect(route('subscription-enquiries.create'))
            ->assertSessionHasErrors('plan_code');

        $this->get(route('subscription-enquiries.create', ['plan' => 'enterprise_unlimited']))
            ->assertOk()
            ->assertSee('The requested plan is not available');

        $this->assertSame(0, SubscriptionEnquiry::query()->count());
    }

    public function test_required_fields_and_formats_are_validated(): void
    {
        $this->post(route('subscription-enquiries.store'), [
            'plan_code' => 'sellora_standard',
            'email' => 'not-an-email',
            'contact_number' => 'call me',
        ])->assertSessionHasErrors(['full_name', 'business_name', 'email', 'contact_number']);

        $this->post(route('subscription-enquiries.store'), $this->payload(['website' => 'http://spam.test']))
            ->assertSessionHasErrors('website');

        $this->assertSame(0, SubscriptionEnquiry::query()->count());
    }

    public function test_duplicate_submission_returns_existing_open_enquiry(): void
    {
        $this->post(route('subscription-enquiries.store'), $this->payload());
        $this->post(route('subscription-enquiries.store'), $this->payload(['email' => '  OWNER@Example.TEST ']))
            ->assertRedirect(route('subscription-enquiries.thanks'))
            ->assertSessionHas('subscription_enquiry_duplicate', true);

        $this->assertSame(1, SubscriptionEnquiry::query()->count());

        // A closed enquiry no longer blocks a fresh one.
        $admin = User::factory()->platformAdmin()->create();
        app(SubscriptionEnquiryService::class)->transition(SubscriptionEnquiry::query()->sole(), SubscriptionEnquiryStatus::Closed, $admin);

        $this->post(route('subscription-enquiries.store'), $this->payload())
            ->assertSessionHas('subscription_enquiry_duplicate', false);
        $this->assertSame(2, SubscriptionEnquiry::query()->count());
    }

    public function test_submissions_are_rate_limited_per_ip(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->post(route('subscription-enquiries.store'), $this->payload(['email' => "lead{$i}@example.test"]))
                ->assertRedirect(route('subscription-enquiries.thanks'));
        }

        $this->post(route('subscription-enquiries.store'), $this->payload(['email' => 'lead6@example.test']))
            ->assertStatus(429);

        $this->assertSame(5, SubscriptionEnquiry::query()->count());
    }

    public function test_signed_in_member_enquiry_links_only_verified_business(): void
    {
        [$user, $business] = $this->memberBusiness('Shop A', 'shop-a');
        [, $other] = $this->memberBusiness('Shop B', 'shop-b');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('subscription-enquiries.store'), $this->payload())
            ->assertRedirect(route('subscription-enquiries.thanks'));

        $enquiry = SubscriptionEnquiry::query()->sole();
        $this->assertSame($user->id, $enquiry->submitted_by_user_id);
        $this->assertSame($business->id, $enquiry->submitted_business_id);

        // A forged business id for a business the user does not belong to is never linked.
        $this->actingAs($user)
            ->post(route('subscription-enquiries.store'), $this->payload([
                'email' => 'forged@example.test',
                'business_id' => $other->id,
            ]))
            ->assertRedirect(route('subscription-enquiries.thanks'));

        $forged = SubscriptionEnquiry::query()->where('email', 'forged@example.test')->sole();
        $this->assertNotSame($other->id, $forged->submitted_business_id);
        $this->assertNotSame($other->id, $forged->business_id);
    }

    public function test_workspace_billing_shows_only_own_business_enquiries(): void
    {
        [$userA, $businessA] = $this->memberBusiness('Shop A', 'shop-a');
        [$userB, $businessB] = $this->memberBusiness('Shop B', 'shop-b');

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->post(route('subscription-enquiries.store'), $this->payload());
        $reference = SubscriptionEnquiry::query()->sole()->reference;

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee($reference)
            ->assertDontSee('Subscribe with Stripe');

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertDontSee($reference)
            ->assertSee('data-testid="subscription-enquiry-cta"', false);
    }

    public function test_non_admins_cannot_access_admin_enquiry_workflow(): void
    {
        [$user, $business] = $this->memberBusiness();
        $enquiry = $this->submitAsGuest();

        $this->get(route('admin.billing.enquiries.index'))->assertRedirect();

        $routes = [
            ['get', route('admin.billing.enquiries.index'), []],
            ['get', route('admin.billing.enquiries.show', $enquiry), []],
            ['post', route('admin.billing.enquiries.status', $enquiry), ['status' => 'contacted']],
            ['post', route('admin.billing.enquiries.verify-payment', $enquiry), ['bank_reference' => 'X', 'confirm_funds_received' => '1']],
            ['post', route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1']],
            ['post', route('admin.billing.enquiries.business', $enquiry), ['business_id' => $business->id]],
        ];

        foreach ($routes as [$method, $url, $data]) {
            $this->actingAs($user)
                ->withSession([BusinessContext::SESSION_KEY => $business->id])
                ->{$method}($url, $data)
                ->assertForbidden();
        }

        $this->assertSame(SubscriptionEnquiryStatus::New, $enquiry->refresh()->status);

        $this->expectException(AccessDeniedHttpException::class);
        app(SubscriptionEnquiryService::class)->transition($enquiry, SubscriptionEnquiryStatus::Contacted, $user);
    }

    public function test_payment_cannot_be_verified_or_activated_before_review(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberBusiness();
        $enquiry = $this->submitAsGuest();

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.business', $enquiry), ['business_id' => $business->id, 'confirm_mismatch' => '1'])
            ->assertSessionHasNoErrors();

        // Approval / verification are not reachable through the generic status endpoint.
        foreach (['approved', 'payment_verified'] as $status) {
            $this->actingAs($admin)
                ->post(route('admin.billing.enquiries.status', $enquiry), ['status' => $status])
                ->assertSessionHasErrors('enquiry');
        }

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
            ->assertSessionHasErrors('enquiry');

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.verify-payment', $enquiry), [
                'bank_reference' => 'BOC-TRX-1',
                'received_amount' => '2990.00',
                'received_currency' => 'LKR',
                'confirm_funds_received' => '1',
            ])
            ->assertSessionHasErrors('enquiry');

        // Moving to "awaiting transfer" / "under review" (customer claims payment) still grants nothing.
        $this->moveToReview($admin, $enquiry);
        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
            ->assertSessionHasErrors('enquiry');

        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::PaymentUnderReview, $enquiry->status);
        $this->assertNull($enquiry->payment_verified_at);
        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(0, BillingCreditAllocation::query()->count());
        $this->assertFalse(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);
    }

    public function test_verification_requires_explicit_confirmation_and_bank_reference(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $enquiry = $this->submitAsGuest();
        $this->moveToReview($admin, $enquiry);

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.verify-payment', $enquiry), ['bank_reference' => 'BOC-TRX-1'])
            ->assertSessionHasErrors('confirm_funds_received');

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.verify-payment', $enquiry), ['confirm_funds_received' => '1'])
            ->assertSessionHasErrors('bank_reference');

        $this->assertSame(SubscriptionEnquiryStatus::PaymentUnderReview, $enquiry->refresh()->status);
    }

    public function test_verified_enquiry_activates_subscription_once_with_audit_trail(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberBusiness();
        $enquiry = $this->submitAsGuest();

        $this->actingAs($admin)->post(route('admin.billing.enquiries.assign', $enquiry))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.billing.enquiries.notes', $enquiry), ['note' => 'Called customer.'])->assertSessionHasNoErrors();
        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.business', $enquiry), ['business_id' => $business->id, 'confirm_mismatch' => '1'])
            ->assertSessionHasNoErrors();
        $this->moveToReview($admin, $enquiry);

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.verify-payment', $enquiry), [
                'bank_reference' => 'BOC-TRX-778899',
                'received_amount' => '2990.00',
                'received_currency' => 'LKR',
                'confirm_funds_received' => '1',
            ])
            ->assertSessionHasNoErrors();

        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::PaymentVerified, $enquiry->status);
        $this->assertSame($admin->id, $enquiry->payment_verified_by_user_id);
        $this->assertSame(SubscriptionEnquiry::PAYMENT_METHOD_MANUAL_BANK_TRANSFER, $enquiry->payment_method);
        $this->assertSame('BOC-TRX-778899', $enquiry->payment_reference);
        // Verification alone does not activate.
        $this->assertSame(0, BillingSubscription::query()->count());

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), [])
            ->assertSessionHasErrors('confirm_activation');

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        // Retried approval is idempotent.
        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
            ->assertSessionHasNoErrors();
        app(SubscriptionEnquiryService::class)->activate($enquiry, $admin);

        $enquiry->refresh();
        $subscription = BillingSubscription::query()->sole();
        $this->assertSame(SubscriptionEnquiryStatus::Approved, $enquiry->status);
        $this->assertSame($subscription->id, $enquiry->billing_subscription_id);
        $this->assertSame($admin->id, $enquiry->activated_by_user_id);
        $this->assertNotNull($enquiry->activated_at);

        $this->assertSame($business->id, $subscription->business_id);
        $this->assertSame(BillingSubscriptionStatus::Active, $subscription->status);
        $this->assertSame('sellora_standard', $subscription->plan_code);
        $this->assertSame('2990.00', (string) $subscription->price_amount);
        $this->assertSame('manual_enquiry:'.$enquiry->id, $subscription->idempotency_key);
        $this->assertSame($admin->id, $subscription->activated_by_user_id);
        $this->assertSame('manual_enquiry:'.$enquiry->reference, $subscription->metadata['payment_reference']);
        $this->assertSame('manual_bank_transfer', $subscription->metadata['payment_method']);
        $this->assertStringNotContainsString('stripe', strtolower(json_encode($subscription->metadata)));
        $this->assertNull($subscription->stripe_subscription_id ?? null);

        $start = CarbonImmutable::instance($subscription->current_period_starts_at);
        $this->assertTrue($start->addMonthNoOverflow()->equalTo(CarbonImmutable::instance($subscription->current_period_ends_at)));

        $allocations = BillingCreditAllocation::query()->where('business_id', $business->id)->get();
        $this->assertCount(1, $allocations);
        $this->assertSame('2000.00', (string) $allocations->first()->original_amount);
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business)['eligible']);

        $this->assertSame(1, SubscriptionEnquiryEvent::query()->where('subscription_enquiry_id', $enquiry->id)->where('event_type', 'subscription_activated')->count());
        $this->assertSame(1, SubscriptionEnquiryEvent::query()->where('subscription_enquiry_id', $enquiry->id)->where('event_type', 'note')->count());
        $this->assertSame(1, SecurityAuditEvent::query()->where('event_type', 'billing.subscription.manual_activated')->where('user_id', $admin->id)->count());
        $this->assertSame(1, SecurityAuditEvent::query()->where('event_type', 'billing.subscription_enquiry.payment_verified')->count());

        $this->actingAs($admin)
            ->get(route('admin.billing.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee($enquiry->reference)
            ->assertSee('Called customer.')
            ->assertDontSee('Activate subscription</button>', false);
    }

    public function test_activation_requires_linked_business(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $enquiry = $this->submitAsGuest();
        $this->moveToReview($admin, $enquiry);
        app(SubscriptionEnquiryService::class)->verifyPayment($enquiry, $admin, 'BOC-1', '2990.00', 'LKR');

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
            ->assertSessionHasErrors('enquiry');

        $this->assertSame(SubscriptionEnquiryStatus::PaymentVerified, $enquiry->refresh()->status);
        $this->assertSame(0, BillingSubscription::query()->count());
    }

    public function test_early_renewal_extends_from_existing_paid_through_without_overlap(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberBusiness();
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $existing = app(SubscriptionBillingService::class)->activatePaidPeriod($business, 'pre-existing', $now->subDay(), $now->addDays(20), $admin, 'offline:1');
        $this->assertSame(1, BillingCreditAllocation::query()->count());

        $enquiry = $this->submitAsGuest();
        app(SubscriptionEnquiryService::class)->linkBusiness($enquiry, $business, $admin, true);
        $this->moveToReview($admin, $enquiry);
        app(SubscriptionEnquiryService::class)->verifyPayment($enquiry, $admin, 'BOC-2', '2990.00', 'LKR');

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
            ->assertSessionHasNoErrors();

        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::Approved, $enquiry->status);
        $renewal = BillingSubscription::query()->findOrFail($enquiry->billing_subscription_id);
        $previousEnd = CarbonImmutable::instance($existing->current_period_ends_at);
        $this->assertTrue(CarbonImmutable::instance($renewal->current_period_starts_at)->equalTo($previousEnd));
        $this->assertTrue(CarbonImmutable::instance($renewal->current_period_ends_at)->equalTo($previousEnd->addMonthNoOverflow()));
        $this->assertSame(SubscriptionBillingService::PERIOD_RULE_CONTINUED, $renewal->metadata['period_rule']);
        $this->assertSame(2, BillingSubscription::query()->count());
        // Welcome credits are one-time; each paid renewal adds renewal credits.
        $this->assertSame(['welcome', 'renewal'], BillingCreditAllocation::query()->orderBy('id')->get()->map(fn ($row) => $row->source->value)->all());
    }

    public function test_rejected_enquiry_cannot_be_verified_or_activated(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberBusiness();
        $enquiry = $this->submitAsGuest();
        app(SubscriptionEnquiryService::class)->linkBusiness($enquiry, $business, $admin, true);
        $this->moveToReview($admin, $enquiry);

        $this->actingAs($admin)
            ->post(route('admin.billing.enquiries.status', $enquiry), ['status' => 'rejected', 'note' => 'Transfer not received.'])
            ->assertSessionHasNoErrors();

        $service = app(SubscriptionEnquiryService::class);
        try {
            $service->verifyPayment($enquiry, $admin, 'BOC-3', '2990.00', 'LKR');
            $this->fail('Rejected enquiry must not be verifiable.');
        } catch (BillingException) {
        }

        try {
            $service->activate($enquiry, $admin);
            $this->fail('Rejected enquiry must not be activatable.');
        } catch (BillingException) {
        }

        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::Rejected, $enquiry->status);
        $this->assertNotNull($enquiry->rejected_at);
        $this->assertSame(0, BillingSubscription::query()->count());
    }

    public function test_activation_rejects_plan_that_billing_cannot_provision(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberBusiness();
        $enquiry = $this->submitAsGuest();
        app(SubscriptionEnquiryService::class)->linkBusiness($enquiry, $business, $admin, true);
        $this->moveToReview($admin, $enquiry);
        app(SubscriptionEnquiryService::class)->verifyPayment($enquiry, $admin, 'BOC-4', '2990.00', 'LKR');

        config(['sellora.billing.subscription_plan_code' => 'sellora_other']);

        $this->expectException(BillingException::class);
        try {
            app(SubscriptionEnquiryService::class)->activate($enquiry, $admin);
        } finally {
            $this->assertSame(0, BillingSubscription::query()->count());
        }
    }

    public function test_subscription_checkout_route_redirects_to_enquiry_in_enquiry_mode_even_with_stripe_configured(): void
    {
        $this->configureStripe();
        [$user, $business] = $this->memberBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('billing.checkout.subscription'))
            ->assertRedirect(route('subscription-enquiries.create', ['plan' => 'sellora_standard']));

        $this->assertSame(0, BillingPaymentPurchase::query()->count());

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertDontSee('Subscribe with Stripe');
    }

    public function test_legacy_stripe_checkout_mode_still_offers_stripe_when_configured(): void
    {
        $this->configureStripe();
        config(['sellora.billing.subscription_acquisition_mode' => 'stripe_checkout']);
        [$user, $business] = $this->memberBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('Subscribe with Stripe')
            ->assertDontSee('data-testid="subscription-enquiry-cta"', false);

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('Enquire about this plan');
    }

    public function test_submitting_enquiry_leaves_free_business_ineligible(): void
    {
        [$user, $business] = $this->memberBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('subscription-enquiries.store'), $this->payload());

        $eligibility = app(SubscriptionBillingService::class)->evaluateEligibility($business);
        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('no_subscription', $eligibility['code']);
        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_admin_index_lists_and_filters_enquiries(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $first = $this->submitAsGuest();
        $this->post(route('subscription-enquiries.store'), $this->payload(['email' => 'second@example.test', 'business_name' => 'Second Shop']));
        app(SubscriptionEnquiryService::class)->transition($first, SubscriptionEnquiryStatus::Contacted, $admin);

        $this->actingAs($admin)
            ->get(route('admin.billing.enquiries.index'))
            ->assertOk()
            ->assertSee($first->reference)
            ->assertSee('Second Shop');

        $this->actingAs($admin)
            ->get(route('admin.billing.enquiries.index', ['status' => 'contacted']))
            ->assertOk()
            ->assertSee($first->reference)
            ->assertDontSee('Second Shop');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'plan_code' => 'sellora_standard',
            'full_name' => 'Nimal Perera',
            'business_name' => 'Perera Fashion',
            'email' => 'owner@example.test',
            'contact_number' => '+94 77 123 4567',
            'estimated_requirements' => 'WhatsApp + Instagram, ~500 chats/month',
            'message' => 'Please call after 5pm.',
        ], $overrides);
    }

    private function submitAsGuest(): SubscriptionEnquiry
    {
        return app(SubscriptionEnquiryService::class)->submit($this->payload())['enquiry'];
    }

    private function moveToReview(User $admin, SubscriptionEnquiry $enquiry): void
    {
        foreach (['contacted', 'awaiting_bank_transfer', 'payment_under_review'] as $status) {
            $this->actingAs($admin)
                ->post(route('admin.billing.enquiries.status', $enquiry), ['status' => $status])
                ->assertSessionHasNoErrors();
        }
    }

    private function configureStripe(): void
    {
        config([
            'stripe.enabled' => true,
            'stripe.secret' => 'sk_test_bizbot_dummy',
            'stripe.webhook_secret' => 'whsec_test_bizbot_secret',
            'stripe.subscription.enabled' => true,
            'stripe.subscription.stripe_price_id' => 'price_sub_test',
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberBusiness(string $name = 'Enquiry Shop', string $slug = 'enquiry-shop'): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::ROLE);

        return [$user, $business];
    }
}
