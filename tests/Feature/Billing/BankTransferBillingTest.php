<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\SubscriptionEnquiryStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Billing\Services\AdminCreditTopUpService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * T7: payment request, slip, admin approval, renewal, reminders, history and audit
 * for subscriptions paid by bank transfer.
 */
class BankTransferBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(SubscriptionEnquiryService::SLIP_DISK);
        $this->withoutMiddleware(ThrottleRequests::class);

        config([
            'stripe.enabled' => false,
            'stripe.subscription.display_amount' => null,
            'stripe.subscription.plan_code' => null,
            'sellora.billing.subscription_plan_code' => 'sellora_standard',
            'sellora.billing.subscription_price_lkr' => '2990.00',
            'sellora.billing.subscription_currency' => 'LKR',
            'sellora.billing.subscription_acquisition_mode' => 'enquiry',
            'sellora.billing.renewal_reminder_days' => 7,
            'sellora.billing.bank_transfer' => [
                'bank_name' => 'Test Bank',
                'branch' => 'Kandy',
                'account_name' => 'BizBot Test Account',
                'account_number' => '000111222333',
            ],
            'sellora.notifications.billing_email_enabled' => false,
            'sellora.notifications.billing_admin_emails' => [],
        ]);

        $this->admin = User::factory()->platformAdmin()->create(['email' => 'ops@bizbot.test']);
    }

    public function test_owner_pays_admin_approves_and_the_payment_is_in_the_history(): void
    {
        [$owner, $business] = $this->shop('a');

        // Price, plan and status sent by the browser are ignored.
        $this->as($owner, $business)->post(route('billing.bank-transfer.store'), [
            'contact_number' => '+94 77 123 4567',
            'quoted_amount' => '1.00',
            'status' => 'approved',
        ])->assertRedirect(route('billing.bank-transfer'))->assertSessionHasNoErrors();

        $enquiry = SubscriptionEnquiry::query()->sole();
        $this->assertSame(SubscriptionEnquiryStatus::AwaitingBankTransfer, $enquiry->status);
        $this->assertSame('2990.00', (string) $enquiry->quoted_amount);
        $this->assertSame($business->id, $enquiry->business_id);

        $this->as($owner, $business)->get(route('billing.bank-transfer'))
            ->assertOk()
            ->assertSee($enquiry->reference)
            ->assertSee('000111222333')
            ->assertSee('data-testid="slip-form"', false);

        $this->uploadSlip($owner, $business, ['customer_reference' => 'APP-55'])->assertSessionHasNoErrors();
        $enquiry->refresh();
        $this->assertSame(SubscriptionEnquiryStatus::PaymentUnderReview, $enquiry->status);
        $this->assertSame('APP-55', $enquiry->customer_reference);
        Storage::disk(SubscriptionEnquiryService::SLIP_DISK)->assertExists($enquiry->evidence_path);
        // A slip is only a claim.
        $this->assertSame(0, BillingSubscription::query()->count());

        $this->actingAs($this->admin)->get(route('admin.billing.enquiries.show', $enquiry))
            ->assertOk()
            ->assertSee(route('admin.billing.enquiries.slip', $enquiry), false)
            ->assertSee('APP-55');
        $this->actingAs($this->admin)->get(route('admin.billing.enquiries.slip', $enquiry))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->verify($enquiry, 'BOC-1')->assertSessionHasNoErrors();
        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($this->admin)
                ->post(route('admin.billing.enquiries.activate', $enquiry), ['confirm_activation' => '1'])
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertTrue(app(SubscriptionBillingService::class)->evaluateEligibility($business->refresh())['eligible']);

        $this->as($owner, $business)->get(route('billing.bank-transfer'))
            ->assertOk()
            ->assertSee('data-testid="payment-history"', false)
            ->assertSee('Create payment request');

        foreach ([
            'billing.bank_transfer.requested' => $owner,
            'billing.bank_transfer.slip_submitted' => $owner,
            'billing.subscription_enquiry.payment_verified' => $this->admin,
            'billing.subscription.manual_activated' => $this->admin,
        ] as $event => $actor) {
            $row = SecurityAuditEvent::query()->where('event_type', $event)->sole();
            $this->assertSame($actor->id, $row->user_id, $event);
            $this->assertSame($business->id, $row->business_id, $event);
        }
    }

    public function test_tenant_b_cannot_see_or_change_tenant_a_payments(): void
    {
        [$ownerA, $businessA] = $this->shop('a');
        [$ownerB, $businessB] = $this->shop('b');

        $paid = $this->requestFor($ownerA, $businessA);
        $this->uploadSlip($ownerA, $businessA);
        $this->approve($paid, 'BOC-A');
        $open = $this->requestFor($ownerA, $businessA);

        $this->as($ownerA, $businessA)->get(route('billing.bank-transfer.slip', $paid->id))->assertOk();

        // B's own page shows nothing of A, and guessing the id gives nothing.
        $page = $this->as($ownerB, $businessB)->get(route('billing.bank-transfer'))->assertOk()
            ->assertDontSee($paid->reference)
            ->assertDontSee($open->reference)
            ->assertDontSee($businessA->name);
        $this->assertSame(0, $page->viewData('payments')->total());
        $this->assertCount(0, $page->viewData('paymentRequests'));
        $this->as($ownerB, $businessB)->get(route('billing.bank-transfer.slip', $paid->id))->assertNotFound();

        // B has no request of its own, so an upload touches nothing.
        $this->uploadSlip($ownerB, $businessB, ['enquiry' => $open->id, 'business_id' => $businessB->id])
            ->assertSessionHasErrors('transfer');
        $this->assertSame(SubscriptionEnquiryStatus::AwaitingBankTransfer, $open->refresh()->status);
        $this->assertNull($open->evidence_path);
        $this->assertSame([], Storage::disk(SubscriptionEnquiryService::SLIP_DISK)->files('subscription-slips/'.$businessB->id));

        // Naming A's business does not open it.
        $this->as($ownerB, $businessB)->get(route('billing.bank-transfer', ['business_id' => $businessA->id]))->assertForbidden();

        $this->assertFalse(app(SubscriptionBillingService::class)->evaluateEligibility($businessB->refresh())['eligible']);
    }

    public function test_a_slip_linked_to_another_owner_by_mistake_is_not_shown_to_them(): void
    {
        [$ownerA, $businessA] = $this->shop('a');
        [$ownerB, $businessB] = $this->shop('b');
        $enquiry = $this->requestFor($ownerA, $businessA);
        $this->uploadSlip($ownerA, $businessA);

        app(SubscriptionEnquiryService::class)->linkBusiness($enquiry, $businessB, $this->admin, true);

        $this->as($ownerB, $businessB)->get(route('billing.bank-transfer.slip', $enquiry->id))->assertNotFound();
        $this->assertSame(1, SecurityAuditEvent::query()->where('event_type', 'billing.subscription_enquiry.business_linked')->count());
    }

    public function test_only_the_billing_owner_can_use_the_page(): void
    {
        [$owner, $business] = $this->shop('a');
        $enquiry = $this->requestFor($owner, $business);
        $this->uploadSlip($owner, $business);

        foreach (['manager', 'agent', 'owner'] as $role) {
            $member = User::factory()->create();
            app(BusinessService::class)->addMembership($business, $member, $role);

            $this->as($member, $business)->get(route('billing.bank-transfer'))->assertForbidden();
            $this->as($member, $business)->post(route('billing.bank-transfer.store'), ['contact_number' => '0771234567'])->assertForbidden();
            $this->uploadSlip($member, $business)->assertForbidden();
            $this->as($member, $business)->get(route('billing.bank-transfer.slip', $enquiry->id))->assertForbidden();
            $this->as($member, $business)->get(route('admin.billing.enquiries.slip', $enquiry))->assertForbidden();
        }

        $this->assertSame(1, SubscriptionEnquiry::query()->count());
    }

    public function test_an_owner_has_one_open_request_across_businesses(): void
    {
        [$owner, $first] = $this->shop('a');
        $second = app(BusinessService::class)->create(['name' => 'Second Shop', 'slug' => 'second-shop']);
        app(BusinessService::class)->addMembership($second, $owner, 'owner');

        $enquiry = $this->requestFor($owner, $first);
        $this->assertSame($enquiry->id, $this->requestFor($owner, $first)->id);
        $this->assertSame($enquiry->id, $this->requestFor($owner, $second)->id);
        $this->assertSame(1, SubscriptionEnquiry::query()->count());
    }

    public function test_the_page_stays_closed_until_bank_details_are_set(): void
    {
        config(['sellora.billing.bank_transfer.account_number' => '']);
        [$owner, $business] = $this->shop('a');

        $this->as($owner, $business)->get(route('billing.bank-transfer'))
            ->assertOk()
            ->assertSee('data-testid="bank-transfer-blocked"', false)
            ->assertDontSee('Create payment request');
        $this->as($owner, $business)->post(route('billing.bank-transfer.store'), ['contact_number' => '0771234567'])
            ->assertSessionHasErrors('transfer');
        $this->assertSame(0, SubscriptionEnquiry::query()->count());
    }

    public function test_slip_file_rules(): void
    {
        [$owner, $business] = $this->shop('a');
        $enquiry = $this->requestFor($owner, $business);

        foreach ([
            null,
            UploadedFile::fake()->create('slip.html', 10, 'text/html'),
            UploadedFile::fake()->create('slip.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('slip.pdf', 5121, 'application/pdf'),
        ] as $file) {
            $this->uploadSlip($owner, $business, ['slip' => $file])->assertSessionHasErrors('slip');
        }

        $this->assertSame(SubscriptionEnquiryStatus::AwaitingBankTransfer, $enquiry->refresh()->status);
        $this->assertSame([], Storage::disk(SubscriptionEnquiryService::SLIP_DISK)->allFiles());
    }

    public function test_customer_sees_the_reason_but_not_the_internal_note_and_can_send_a_new_slip(): void
    {
        [$owner, $business] = $this->shop('a');
        $enquiry = $this->requestFor($owner, $business);
        $this->uploadSlip($owner, $business);
        $firstSlip = $enquiry->refresh()->evidence_path;

        // The slip cannot be swapped while it is being checked.
        $this->uploadSlip($owner, $business)->assertSessionHasErrors('transfer');
        $this->assertSame($firstSlip, $enquiry->refresh()->evidence_path);

        $this->actingAs($this->admin)->post(route('admin.billing.enquiries.status', $enquiry), [
            'status' => 'awaiting_bank_transfer',
            'note' => 'Looks edited, watch this one.',
            'customer_message' => 'The slip is not readable. Please upload it again.',
        ])->assertSessionHasNoErrors();

        $this->as($owner, $business)->get(route('billing.bank-transfer'))
            ->assertSee('The slip is not readable. Please upload it again.')
            ->assertDontSee('Looks edited');
        $mail = BillingNotification::query()->where('type', 'enquiry_status')->latest('id')->firstOrFail();
        $context = json_encode($mail->context);
        $this->assertStringContainsString('not readable', $context);
        $this->assertStringNotContainsString('Looks edited', $context);

        $this->uploadSlip($owner, $business)->assertSessionHasNoErrors();
        $enquiry->refresh();
        $this->assertNull($enquiry->customer_message);
        $this->assertNotSame($firstSlip, $enquiry->evidence_path);
        Storage::disk(SubscriptionEnquiryService::SLIP_DISK)->assertExists([$firstSlip, $enquiry->evidence_path]);

        $this->actingAs($this->admin)->post(route('admin.billing.enquiries.status', $enquiry), [
            'status' => 'rejected',
            'customer_message' => 'The money did not arrive.',
        ])->assertSessionHasNoErrors();

        $this->as($owner, $business)->get(route('billing.bank-transfer'))
            ->assertSee('The money did not arrive.')
            ->assertSee('Create payment request');
        $this->assertSame(2, SecurityAuditEvent::query()
            ->where('event_type', 'billing.subscription_enquiry.status_changed')
            ->where('user_id', $this->admin->id)
            ->count());
    }

    public function test_one_bank_transfer_cannot_pay_twice(): void
    {
        [$ownerA, $businessA] = $this->shop('a');
        [$ownerB, $businessB] = $this->shop('b');

        $first = $this->requestFor($ownerA, $businessA);
        $this->uploadSlip($ownerA, $businessA);
        $this->approve($first, 'BOC 123');

        $second = $this->requestFor($ownerB, $businessB);
        $this->uploadSlip($ownerB, $businessB);
        $this->verify($second, ' boc  123 ')->assertSessionHasErrors('enquiry');
        $this->assertStringContainsString($first->reference, session('errors')->first('enquiry'));

        // Credit top-ups share the same rule, in both directions.
        $topUps = app(AdminCreditTopUpService::class);
        $topUps->topUp($businessB, '2990.00', 'SAMPATH-9', $this->admin);
        $this->verify($second, 'sampath-9')->assertSessionHasErrors('enquiry');
        $this->assertSame(SubscriptionEnquiryStatus::PaymentUnderReview, $second->refresh()->status);

        try {
            $topUps->topUp($businessB, '2990.00', 'boc 123', $this->admin);
            $this->fail('A subscription payment must not also add credits.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('subscription payment', $e->getMessage());
        }

        $this->verify($second, 'BOC 124')->assertSessionHasNoErrors();
    }

    public function test_renewal_keeps_paid_days_when_early_and_starts_fresh_when_late(): void
    {
        [$owner, $business] = $this->shop('a');

        $first = $this->pay($owner, $business, 'R1');
        $this->travel(20)->days();
        $early = $this->pay($owner, $business, 'R2');
        $this->assertTrue($early->current_period_starts_at->equalTo($first->current_period_ends_at));

        $this->travelTo($early->current_period_ends_at->copy()->addDays(5));
        $late = $this->pay($owner, $business, 'R3');
        $this->assertTrue($late->current_period_starts_at->greaterThan($early->current_period_ends_at));

        $history = app(SubscriptionBillingService::class)->paymentHistory($business->refresh());
        $this->assertSame([$late->id, $early->id, $first->id], collect($history->items())->pluck('id')->all());
    }

    public function test_reminders_go_out_a_week_before_a_day_before_and_after_the_end_once_each(): void
    {
        [$owner, $business] = $this->shop('a');
        // Ends 20 March 15:00 in Colombo.
        $end = CarbonImmutable::parse('2027-03-20 15:00', 'Asia/Colombo')->utc();
        app(SubscriptionBillingService::class)->activatePaidPeriod($business, 'seed', $end->subMonth(), $end, $this->admin, 'seed');

        $expected = [
            '2027-03-12' => [0, 0],
            '2027-03-13' => [1, 0],
            '2027-03-16' => [1, 0],
            '2027-03-19' => [2, 0],
            '2027-03-20' => [2, 0],
            '2027-03-21' => [2, 1],
            '2027-03-22' => [2, 1],
            '2027-04-10' => [2, 1],
        ];
        foreach ($expected as $day => [$reminders, $expired]) {
            $this->travelTo(CarbonImmutable::parse($day.' 09:00', 'Asia/Colombo'));
            $this->artisan('sellora:billing-renewal-reminders')->assertSuccessful();
            $this->artisan('sellora:billing-renewal-reminders')->assertSuccessful();

            $this->assertSame($reminders, $this->notices('subscription_expiring', $owner), $day);
            $this->assertSame($expired, $this->notices('subscription_expired', $owner), $day);
        }
    }

    public function test_a_renewed_subscription_gets_no_expiry_notice(): void
    {
        [$owner, $business] = $this->shop('a');
        $first = $this->pay($owner, $business, 'N1');
        $this->travel(20)->days();
        $this->pay($owner, $business, 'N2');

        $this->travelTo($first->current_period_ends_at->copy()->addDay());
        $this->artisan('sellora:billing-renewal-reminders')->assertSuccessful();

        $this->assertSame(0, $this->notices('subscription_expired', $owner));
        $this->assertSame(0, $this->notices('subscription_expiring', $owner));
    }

    public function test_billing_pages_warn_before_the_end_without_email(): void
    {
        [$owner, $business] = $this->shop('a');
        $period = $this->pay($owner, $business, 'W1');

        foreach (['billing.usage', 'billing.bank-transfer'] as $route) {
            $this->travelTo($period->current_period_ends_at->copy()->subDays(10));
            $this->as($owner, $business)->get(route($route))->assertOk()->assertDontSee('data-testid="renewal-due"', false);

            $this->travelTo($period->current_period_ends_at->copy()->subDays(3));
            $this->as($owner, $business)->get(route($route))->assertOk()->assertSee('data-testid="renewal-due"', false);

            $this->travelTo($period->current_period_ends_at->copy()->addDay());
            $this->as($owner, $business)->get(route($route))->assertOk()
                ->assertDontSee('data-testid="renewal-due"', false)
                ->assertSee('Subscription expired');
        }
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function shop(string $key): array
    {
        $owner = User::factory()->create(['email' => 'owner-'.$key.'@shop.test']);
        $business = app(BusinessService::class)->create(['name' => 'Shop '.strtoupper($key).' Fashion', 'slug' => 'shop-'.$key]);
        app(BusinessService::class)->addMembership($business, $owner, 'owner');

        return [$owner, $business];
    }

    private function as(User $user, Business $business): static
    {
        return $this->actingAs($user)->withSession([BusinessContext::SESSION_KEY => $business->id]);
    }

    private function requestFor(User $owner, Business $business): SubscriptionEnquiry
    {
        return app(SubscriptionEnquiryService::class)->requestBankTransfer($business->refresh(), $owner, '0771234567');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function uploadSlip(User $user, Business $business, array $data = []): TestResponse
    {
        return $this->as($user, $business)->post(
            route('billing.bank-transfer.slip.store'),
            $data + ['slip' => UploadedFile::fake()->create('slip.pdf', 100, 'application/pdf')],
        );
    }

    private function verify(SubscriptionEnquiry $enquiry, string $bankReference): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.billing.enquiries.verify-payment', $enquiry), [
            'bank_reference' => $bankReference,
            'received_amount' => '2990.00',
            'received_currency' => 'LKR',
            'confirm_funds_received' => '1',
        ]);
    }

    private function approve(SubscriptionEnquiry $enquiry, string $bankReference): BillingSubscription
    {
        $service = app(SubscriptionEnquiryService::class);
        $service->verifyPayment($enquiry, $this->admin, $bankReference, '2990.00', 'LKR');

        return BillingSubscription::query()->findOrFail($service->activate($enquiry, $this->admin)->billing_subscription_id);
    }

    private function pay(User $owner, Business $business, string $bankReference): BillingSubscription
    {
        $enquiry = $this->requestFor($owner, $business);
        $this->uploadSlip($owner, $business)->assertSessionHasNoErrors();

        return $this->approve($enquiry, $bankReference);
    }

    private function notices(string $type, User $owner): int
    {
        return BillingNotification::query()->where('type', $type)->where('recipient_email', $owner->email)->count();
    }
}
