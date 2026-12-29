<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\SubscriptionEnquiryStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P1-A verified amount, P1-B renewal from paid-through, link-business owner
 * confirmation, and enquiry notifications for the manual bank-transfer path.
 */
class BankTransferVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'stripe.enabled' => false,
            'stripe.subscription.display_amount' => null,
            'stripe.subscription.plan_code' => null,
            'stripe.subscription.welcome_credits' => '2000.00',
            'sellora.billing.subscription_plan_code' => 'sellora_standard',
            'sellora.billing.subscription_price_lkr' => '2990.00',
            'sellora.billing.subscription_currency' => 'LKR',
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.subscription_acquisition_mode' => 'enquiry',
            'sellora.notifications.billing_email_enabled' => false,
            'sellora.notifications.billing_admin_emails' => [],
        ]);

        $this->admin = User::factory()->platformAdmin()->create(['email' => 'ops@bizbot.test']);
    }

    public function test_underpayment_overpayment_and_wrong_currency_are_rejected(): void
    {
        $enquiry = $this->enquiryUnderReview();

        foreach ([['2989.99', 'LKR', 'Underpayment'], ['2990.01', 'LKR', 'Overpayment'], ['2990.00', 'USD', 'Currency']] as [$amount, $currency, $expected]) {
            $this->actingAs($this->admin)
                ->post(route('admin.billing.enquiries.verify-payment', $enquiry), [
                    'bank_reference' => 'BOC-1',
                    'received_amount' => $amount,
                    'received_currency' => $currency,
                    'confirm_funds_received' => '1',
                ])
                ->assertSessionHasErrors('enquiry');

            $this->assertStringContainsString($expected, session('errors')->first('enquiry'));
        }

        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::PaymentUnderReview, $enquiry->status);
        $this->assertNull($enquiry->verified_amount);
    }

    public function test_amount_format_is_strict(): void
    {
        $enquiry = $this->enquiryUnderReview();

        foreach (['2,990', '2990.001', '-2990', 'abc', ''] as $amount) {
            $this->actingAs($this->admin)
                ->post(route('admin.billing.enquiries.verify-payment', $enquiry), [
                    'bank_reference' => 'BOC-1',
                    'received_amount' => $amount,
                    'received_currency' => 'LKR',
                    'confirm_funds_received' => '1',
                ])
                ->assertSessionHasErrors('received_amount');
        }
    }

    public function test_exact_amount_is_recorded_and_shown_to_admin(): void
    {
        $enquiry = $this->enquiryUnderReview();

        $this->actingAs($this->admin)
            ->post(route('admin.billing.enquiries.verify-payment', $enquiry), [
                'bank_reference' => 'BOC-777',
                'received_amount' => '2990',
                'received_currency' => 'lkr',
                'confirm_funds_received' => '1',
            ])
            ->assertSessionHasNoErrors();

        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::PaymentVerified, $enquiry->status);
        $this->assertSame('2990.00', (string) $enquiry->verified_amount);
        $this->assertSame('LKR', $enquiry->verified_currency);

        $this->actingAs($this->admin)
            ->get(route('admin.billing.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee('data-testid="enquiry-expected-amount"', false)
            ->assertSee('2990.00 LKR')
            ->assertSee('(matches quote)');
    }

    public function test_legacy_verified_enquiry_without_amount_must_be_reverified_before_activation(): void
    {
        $business = $this->ownedBusiness('legacy@bizbot.test');
        $enquiry = $this->enquiryUnderReview('legacy@bizbot.test');
        app(SubscriptionEnquiryService::class)->linkBusiness($enquiry, $business, $this->admin);
        // Simulate a row verified before verified_amount existed.
        $enquiry->forceFill([
            'status' => SubscriptionEnquiryStatus::PaymentVerified,
            'payment_verified_at' => now(),
            'payment_reference' => 'OLD-REF',
        ])->save();

        try {
            app(SubscriptionEnquiryService::class)->activate($enquiry, $this->admin);
            $this->fail('Activation must require a verified amount.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('verified amount', $e->getMessage());
        }
        $this->assertSame(0, BillingSubscription::query()->count());

        $this->actingAs($this->admin)
            ->get(route('admin.billing.enquiries.show', $enquiry))
            ->assertSee('Re-verify with the exact amount received');

        app(SubscriptionEnquiryService::class)->verifyPayment($enquiry, $this->admin, 'OLD-REF', '2990.00', 'LKR');
        app(SubscriptionEnquiryService::class)->activate($enquiry, $this->admin);
        $this->assertSame(1, BillingSubscription::query()->count());
    }

    public function test_activation_blocked_when_configured_price_changed_after_quote(): void
    {
        $business = $this->ownedBusiness('price@bizbot.test');
        $enquiry = $this->enquiryUnderReview('price@bizbot.test');
        $service = app(SubscriptionEnquiryService::class);
        $service->linkBusiness($enquiry, $business, $this->admin);
        $service->verifyPayment($enquiry, $this->admin, 'BOC-9', '2990.00', 'LKR');

        config(['sellora.billing.subscription_price_lkr' => '3490.00']);

        $this->expectException(BillingException::class);
        $service->activate($enquiry, $this->admin);
    }

    public function test_renewal_timing_early_on_time_and_late(): void
    {
        $business = $this->ownedBusiness('renew@bizbot.test');
        $billing = app(SubscriptionBillingService::class);
        $now = CarbonImmutable::now('UTC')->startOfSecond();

        // Early: 10 days left → continues from paid-through.
        $first = $billing->activatePaidPeriod($business, 'seed', $now->subDays(20), $now->addDays(10), $this->admin, 'offline:seed');
        $early = $this->activateEnquiryFor($business, 'renew@bizbot.test', 'E1');
        $this->assertTrue(CarbonImmutable::instance($early->current_period_starts_at)->equalTo(CarbonImmutable::instance($first->current_period_ends_at)));

        // On time: exactly at the end.
        $this->travelTo(CarbonImmutable::instance($early->current_period_ends_at));
        $onTime = $this->activateEnquiryFor($business, 'renew@bizbot.test', 'E2');
        $this->assertTrue(CarbonImmutable::instance($onTime->current_period_starts_at)->equalTo(CarbonImmutable::instance($early->current_period_ends_at)));

        // Late: lapsed bank-transfer subscription starts at activation (no back-fill, grace 0).
        $this->travelTo(CarbonImmutable::instance($onTime->current_period_ends_at)->addDays(4));
        $late = $this->activateEnquiryFor($business, 'renew@bizbot.test', 'E3');
        $this->assertSame(SubscriptionBillingService::PERIOD_RULE_STARTED_AT_PAYMENT, $late->metadata['period_rule']);
        $this->assertTrue(CarbonImmutable::instance($late->current_period_starts_at)->greaterThan(CarbonImmutable::instance($onTime->current_period_ends_at)));

        $this->assertSame(4, BillingSubscription::query()->count());
    }

    public function test_concurrent_duplicate_activation_creates_one_period(): void
    {
        $business = $this->ownedBusiness('dup@bizbot.test');
        $enquiry = $this->enquiryUnderReview('dup@bizbot.test');
        $service = app(SubscriptionEnquiryService::class);
        $service->linkBusiness($enquiry, $business, $this->admin);
        $service->verifyPayment($enquiry, $this->admin, 'BOC-D', '2990.00', 'LKR');

        $service->activate($enquiry, $this->admin);
        $service->activate(SubscriptionEnquiry::query()->findOrFail($enquiry->id), $this->admin);
        app(SubscriptionBillingService::class)->activateNextPaidPeriod(
            $business, 'manual_enquiry:'.$enquiry->id, '2990.00', 'LKR', 'manual_enquiry:'.$enquiry->reference, 'manual_bank_transfer', $this->admin,
        );

        $this->assertSame(1, BillingSubscription::query()->count());
    }

    public function test_linking_mismatched_business_requires_confirmation_and_shows_owner(): void
    {
        $business = $this->ownedBusiness('someone-else@bizbot.test');
        $enquiry = $this->enquiryUnderReview('customer@bizbot.test');

        $this->actingAs($this->admin)
            ->get(route('admin.billing.enquiries.show', $enquiry))
            ->assertOk();

        $this->actingAs($this->admin)
            ->post(route('admin.billing.enquiries.business', $enquiry), ['business_id' => $business->id])
            ->assertSessionHasErrors('enquiry');
        $this->assertNull($enquiry->refresh()->business_id);

        $this->actingAs($this->admin)
            ->post(route('admin.billing.enquiries.business', $enquiry), ['business_id' => $business->id, 'confirm_mismatch' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame($business->id, $enquiry->refresh()->business_id);

        $this->actingAs($this->admin)
            ->get(route('admin.billing.enquiries.show', $enquiry))
            ->assertSee('data-testid="enquiry-link-review"', false)
            ->assertSee('someone-else@bizbot.test')
            ->assertSee('billing owner email does not match');

        $event = $enquiry->events()->where('event_type', 'business_linked')->sole();
        $this->assertTrue($event->metadata['mismatch_confirmed']);
    }

    public function test_matching_owner_email_links_without_confirmation(): void
    {
        $business = $this->ownedBusiness('match@bizbot.test');
        $enquiry = $this->enquiryUnderReview('match@bizbot.test');

        $this->actingAs($this->admin)
            ->post(route('admin.billing.enquiries.business', $enquiry), ['business_id' => $business->id])
            ->assertSessionHasNoErrors();
    }

    public function test_enquiry_lifecycle_notifications_are_recorded_once_and_not_claimed_delivered(): void
    {
        $business = $this->ownedBusiness('notify@bizbot.test');
        $enquiry = $this->enquiryUnderReview('notify@bizbot.test');
        $service = app(SubscriptionEnquiryService::class);

        $this->assertSame(1, BillingNotification::query()->where('type', 'enquiry_submitted')->where('audience', 'admin')->count());
        $this->assertSame(1, BillingNotification::query()->where('type', 'enquiry_received')->where('audience', 'customer')->count());
        $this->assertSame(3, BillingNotification::query()->where('type', 'enquiry_status')->count());

        $service->linkBusiness($enquiry, $business, $this->admin);
        $service->verifyPayment($enquiry, $this->admin, 'BOC-N', '2990.00', 'LKR');
        $service->activate($enquiry, $this->admin);
        $service->activate($enquiry, $this->admin);

        $this->assertSame(1, BillingNotification::query()->where('type', 'subscription_activated')->count());
        // Email disabled: recorded for manual follow-up, never marked sent.
        $this->assertSame(0, BillingNotification::query()->where('status', BillingNotification::STATUS_SENT)->count());
        $this->assertGreaterThan(0, BillingNotification::query()->where('status', BillingNotification::STATUS_NOT_SENT)->count());
        foreach (BillingNotification::query()->get() as $row) {
            $this->assertStringNotContainsString('Delivered', $row->statusLabel());
        }
    }

    private function activateEnquiryFor(Business $business, string $email, string $ref): BillingSubscription
    {
        $enquiry = $this->enquiryUnderReview($email, $ref);
        $service = app(SubscriptionEnquiryService::class);
        $service->linkBusiness($enquiry, $business, $this->admin);
        $service->verifyPayment($enquiry, $this->admin, 'BOC-'.$ref, '2990.00', 'LKR');
        $service->activate($enquiry, $this->admin);

        return BillingSubscription::query()->findOrFail($enquiry->refresh()->billing_subscription_id);
    }

    private function enquiryUnderReview(string $email = 'customer@bizbot.test', string $suffix = ''): SubscriptionEnquiry
    {
        $service = app(SubscriptionEnquiryService::class);
        $enquiry = $service->submit([
            'plan_code' => 'sellora_standard',
            'full_name' => 'Nimal Perera',
            'business_name' => 'Perera Fashion '.$suffix,
            'email' => $email,
            'contact_number' => '+94 77 123 4567',
        ])['enquiry'];

        if ($enquiry->status !== SubscriptionEnquiryStatus::New) {
            $service->transition($enquiry, SubscriptionEnquiryStatus::Closed, $this->admin);
            $enquiry = $service->submit([
                'plan_code' => 'sellora_standard',
                'full_name' => 'Nimal Perera',
                'business_name' => 'Perera Fashion '.$suffix,
                'email' => $email,
                'contact_number' => '+94 77 123 4567',
            ])['enquiry'];
        }

        foreach ([SubscriptionEnquiryStatus::Contacted, SubscriptionEnquiryStatus::AwaitingBankTransfer, SubscriptionEnquiryStatus::PaymentUnderReview] as $status) {
            $service->transition($enquiry, $status, $this->admin);
        }

        return $enquiry->refresh();
    }

    private function ownedBusiness(string $email): Business
    {
        $user = User::factory()->create(['email' => $email]);
        $business = app(BusinessService::class)->create(['name' => 'Shop '.$email, 'slug' => 'shop-'.substr(md5($email), 0, 8)]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return $business;
    }
}
