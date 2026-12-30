<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Models\PayHereNotification;
use App\Domain\Billing\PayHere\PayHereSubscriptionService;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Billing\Concerns\InteractsWithPayHere;
use Tests\TestCase;

/**
 * Stage 1B adversarial regression tests. md5sig authenticates only
 * merchant_id, order_id, payhere_amount, payhere_currency and status_code;
 * every other field below is attacker-controllable on a replayed callback.
 */
class PayHereSecurityAuditTest extends TestCase
{
    use InteractsWithPayHere;
    use RefreshDatabase;

    private const SUB_A = '4200000001';

    private const SUB_B = '4200000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePayHere();
    }

    // ---- Renewals require independent confirmation -------------------------

    public function test_without_api_a_replayed_success_with_forged_unsigned_fields_never_extends(): void
    {
        [$agreement, , $first] = $this->activeAgreement();
        // Inside the old "renewal window", counter advanced, fresh payment id.
        $this->travelTo(CarbonImmutable::instance($first->current_period_ends_at)->subDay());

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', [
            'payment_id' => 'FORGED1',
            'item_rec_install_paid' => '2',
        ]))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('FORGED1'));
        $this->assertTrue($agreement->refresh()->requires_admin_action);
    }

    public function test_without_api_even_a_genuine_renewal_is_held_for_reconciliation(): void
    {
        [$agreement, , $first] = $this->activeAgreement();
        $this->travelTo(CarbonImmutable::instance($first->current_period_ends_at)->addHour());

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', [
            'payment_id' => 'R2',
            'item_rec_install_paid' => '2',
        ]))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('R2'));
    }

    public function test_api_confirmed_renewal_applies_once(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        $this->fakeApi([self::SUB_A => [$this->apiPayment($agreement, 'R2')]]);

        $fields = $this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']);
        $this->postNotify($fields)->assertOk();
        $this->postNotify($fields)->assertOk();
        $this->postNotify(array_merge($fields, ['message_type' => 'AUTHORIZATION_SUCCESS']))->assertOk();
        $this->postNotify(array_merge($fields, ['item_rec_install_paid' => '7']))->assertOk();

        $this->assertSame(2, BillingSubscription::query()->count());
        $this->assertSame(1, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:R2')->count());
        $this->assertSame(['welcome', 'renewal'], BillingCreditAllocation::query()->orderBy('id')->get()->map(fn ($row) => $row->source->value)->all());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function ambiguousApiResponses(): iterable
    {
        yield 'payment belongs to another order' => [['order_id' => 'SLROTHERORDER']];
        yield 'order id missing' => [['order_id' => null]];
        yield 'status not received' => [['status' => 'PENDING']];
        yield 'chargedback status' => [['status' => 'CHARGEDBACK']];
        yield 'amount differs' => [['amount' => 1990.0]];
        yield 'currency differs' => [['currency' => 'USD']];
        yield 'amount not numeric' => [['amount' => 'abc']];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('ambiguousApiResponses')]
    public function test_ambiguous_or_mismatching_api_payment_is_held(array $override): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        $payment = array_merge($this->apiPayment($agreement, 'R2'), $override);
        if (array_key_exists('order_id', $override) && $override['order_id'] === null) {
            unset($payment['order_id']);
        }
        $this->fakeApi([self::SUB_A => [$payment]]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('R2'));
    }

    public function test_duplicate_api_entries_for_one_payment_id_are_ambiguous(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        $this->fakeApi([self::SUB_A => [
            $this->apiPayment($agreement, 'R2'),
            array_merge($this->apiPayment($agreement, 'R2'), ['status' => 'REFUNDED']),
        ]]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('R2'));
    }

    public function test_api_http_error_with_success_shaped_body_is_held(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        Http::fake([
            'sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 600]),
            'sandbox.payhere.lk/merchant/v1/subscription/*' => Http::response([
                'status' => 1,
                'data' => [$this->apiPayment($agreement, 'R2')],
            ], 500),
        ]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('R2'));
    }

    public function test_api_timeout_token_failure_and_garbage_are_held(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();

        $cases = [
            'TIMEOUT' => fn () => Http::fake(fn () => throw new ConnectionException('Operation timed out')),
            'TOKEN401' => fn () => Http::fake(['*' => Http::response(['error' => 'invalid_client'], 401)]),
            'GARBAGE' => fn () => Http::fake([
                'sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok2', 'expires_in' => 600]),
                '*' => Http::response('<html>gateway</html>', 200),
            ]),
            'EMPTY' => fn () => Http::fake([
                'sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok3', 'expires_in' => 600]),
                '*' => Http::response(['status' => 1, 'data' => []]),
            ]),
        ];

        foreach ($cases as $paymentId => $fake) {
            cache()->flush();
            $fake();
            $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => $paymentId, 'item_rec_install_paid' => '2']))->assertOk();
            $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome($paymentId), $paymentId);
        }

        $this->assertSame(1, BillingSubscription::query()->count());
    }

    public function test_api_without_bound_subscription_id_holds_renewal(): void
    {
        $this->configurePayHereApi();
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $init = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => 'INIT']);
        unset($init['subscription_id']);
        $this->postNotify($init)->assertOk();
        $this->assertNull($agreement->refresh()->payhere_subscription_id);
        Http::fake();

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('R2'));
        Http::assertNothingSent();
    }

    // ---- Installment counter is unsigned and not a replay gate -------------

    public function test_out_of_order_installments_confirmed_by_api_each_apply_once(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        $this->fakeApi([self::SUB_A => [$this->apiPayment($agreement, 'R2'), $this->apiPayment($agreement, 'R3')]]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R3', 'item_rec_install_paid' => '3']))->assertOk();
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();
        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(3, BillingSubscription::query()->count());
        $this->assertSame(3, $agreement->refresh()->installments_paid);
    }

    public function test_unchanged_counter_on_confirmed_payment_still_applies(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        $this->fakeApi([self::SUB_A => [$this->apiPayment($agreement, 'R2')]]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '1']))->assertOk();

        $this->assertSame(PayHereNotification::OUTCOME_APPLIED, $this->outcome('R2'));
    }

    public function test_forged_huge_counter_cannot_poison_future_renewals(): void
    {
        $this->configurePayHereApi();
        [$agreement] = $this->activeAgreement();
        $this->fakeApi([self::SUB_A => [$this->apiPayment($agreement, 'R2'), $this->apiPayment($agreement, 'R3')]]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '999999']))->assertOk();
        $this->assertSame(2, $agreement->refresh()->installments_paid);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R3', 'item_rec_install_paid' => '3']))->assertOk();
        $this->assertSame(PayHereNotification::OUTCOME_APPLIED, $this->outcome('R3'));
    }

    // ---- Unsigned message_type cannot drive lifecycle transitions ----------

    public function test_relabelled_stopped_or_complete_does_not_change_agreement_state(): void
    {
        foreach (['RECURRING_STOPPED', 'RECURRING_COMPLETE'] as $i => $type) {
            [$agreement] = $this->activeAgreement('shop-'.$i, 'owner'.$i.'@payhere.test', 'SUB'.$i);
            // Same md5sig as the captured success callback: only message_type changed.
            $this->postNotify($this->notification($agreement, $type, '2', ['payment_id' => 'LC'.$i, 'subscription_id' => 'SUB'.$i]))->assertOk();

            $agreement->refresh();
            $this->assertSame(PayHereAgreementStatus::Active, $agreement->status, $type);
            $this->assertTrue($agreement->requires_admin_action, $type);
            $this->assertNull($agreement->stopped_at);
            $this->assertNull($agreement->completed_at);
        }
    }

    public function test_unsigned_stop_does_not_complete_a_pending_cancellation(): void
    {
        [$agreement, $business, , $user] = $this->activeAgreement();
        app(PayHereSubscriptionService::class)->requestCancellation($business, $user);
        $this->assertSame(PayHereAgreementStatus::CancelRequested, $agreement->refresh()->status);

        $this->postNotify($this->notification($agreement, 'RECURRING_STOPPED', '-1', ['payment_id' => 'STOP1']))->assertOk();

        $agreement->refresh();
        $this->assertSame(PayHereAgreementStatus::CancelRequested, $agreement->status);
        $this->assertTrue($agreement->requires_admin_action);
    }

    // ---- Payment uniqueness across agreements ------------------------------

    public function test_payment_id_already_applied_cannot_activate_another_agreement(): void
    {
        [$agreementA] = $this->activeAgreement('shop-a', 'a@payhere.test', self::SUB_A, 'SHARED');
        [$userB, $businessB] = $this->ownerWithBusiness('shop-b', 'b@payhere.test');
        $agreementB = $this->pendingAgreement($businessB, $userB);

        $this->postNotify($this->notification($agreementB, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => 'SHARED', 'subscription_id' => self::SUB_B]))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:SHARED')->count());
        $this->assertSame(PayHereNotification::OUTCOME_HELD, PayHereNotification::query()->where('agreement_id', $agreementB->id)->value('outcome'));
        unset($agreementA);
    }

    public function test_admin_cannot_approve_a_held_payment_already_applied_elsewhere(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [$agreementB] = $this->activeAgreement('shop-b', 'b@payhere.test', self::SUB_B);

        // B receives a renewal carrying payment id SHARED; it is held (no API confirmation).
        $this->postNotify($this->notification($agreementB, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'SHARED', 'subscription_id' => self::SUB_B, 'item_rec_install_paid' => '2']))->assertOk();
        $held = PayHereNotification::query()->where('agreement_id', $agreementB->id)->where('payhere_payment_id', 'SHARED')->sole();
        $this->assertSame(PayHereNotification::OUTCOME_HELD, $held->outcome);

        // Later the same payment id is genuinely applied to agreement A.
        $this->activeAgreement('shop-a', 'a@payhere.test', self::SUB_A, 'SHARED');

        try {
            app(PayHereSubscriptionService::class)->approveHeldPayment($held, $admin, 'Checked portal');
            $this->fail('Approval must be refused for a payment id already applied.');
        } catch (BillingException $e) {
            $this->assertStringContainsString('already applied', $e->getMessage());
        }

        $this->assertSame(1, BillingSubscription::query()->where('idempotency_key', 'payhere_payment:SHARED')->count());
    }

    public function test_database_rejects_a_second_applied_notification_for_the_same_payment(): void
    {
        [$agreementA] = $this->activeAgreement('shop-a', 'a@payhere.test', self::SUB_A, 'DBUNIQ');
        [$agreementB] = $this->activeAgreement('shop-b', 'b@payhere.test', self::SUB_B);

        $this->expectException(UniqueConstraintViolationException::class);
        PayHereNotification::query()->create([
            'dedupe_key' => hash('sha256', 'race'),
            'agreement_id' => $agreementB->id,
            'business_id' => $agreementB->business_id,
            'billing_owner_id' => $agreementB->billing_owner_id,
            'order_id' => $agreementB->order_id,
            'payhere_payment_id' => 'DBUNIQ',
            'status_code' => 2,
            'kind' => PayHereNotification::KIND_RENEWAL,
            'signature_verified' => true,
            'outcome' => PayHereNotification::OUTCOME_APPLIED,
            'received_at' => now(),
        ]);
        unset($agreementA);
    }

    // ---- Repeated activation and ownership ---------------------------------

    public function test_repeated_authorization_success_grants_one_period_and_one_welcome_credit(): void
    {
        [$agreement] = $this->activeAgreement();

        foreach (['INIT-B', 'INIT-C', 'INIT-D'] as $paymentId) {
            $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => $paymentId]))->assertOk();
        }

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(1, BillingCreditAllocation::query()->count());
    }

    public function test_renewal_is_held_if_business_billing_owner_no_longer_matches_agreement(): void
    {
        $this->configurePayHereApi();
        [$agreement, $business] = $this->activeAgreement();
        $this->fakeApi([self::SUB_A => [$this->apiPayment($agreement, 'R2')]]);
        $other = BillingOwner::query()->create(['owner_user_id' => User::factory()->create()->id]);
        Business::query()->whereKey($business->id)->update(['billing_owner_id' => $other->id]);

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'item_rec_install_paid' => '2']))->assertOk();

        $this->assertSame(PayHereNotification::OUTCOME_HELD, $this->outcome('R2'));
        $this->assertSame(0, BillingSubscription::query()->where('billing_owner_id', $other->id)->count());
    }

    public function test_forged_subscription_id_on_renewal_is_rejected_and_never_rebinds(): void
    {
        [$agreement] = $this->activeAgreement();

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', ['payment_id' => 'R2', 'subscription_id' => '4299999999']))->assertOk();

        $this->assertSame(PayHereNotification::OUTCOME_REJECTED, $this->outcome('R2'));
        $this->assertSame(self::SUB_A, $agreement->refresh()->payhere_subscription_id);
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * @return array{0: PayHereAgreement, 1: Business, 2: BillingSubscription, 3: User}
     */
    private function activeAgreement(string $slug = 'payhere-shop', string $email = 'owner@payhere.test', string $subscriptionId = self::SUB_A, ?string $paymentId = null): array
    {
        [$user, $business] = $this->ownerWithBusiness($slug, $email);
        $agreement = $this->pendingAgreement($business, $user);
        $paymentId ??= 'INIT-'.$slug;
        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', [
            'payment_id' => $paymentId,
            'subscription_id' => $subscriptionId,
        ]))->assertOk();

        return [
            $agreement->refresh(),
            $business,
            BillingSubscription::query()->where('idempotency_key', 'payhere_payment:'.$paymentId)->sole(),
            $user,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function apiPayment(PayHereAgreement $agreement, string $paymentId): array
    {
        return [
            'payment_id' => $paymentId,
            'order_id' => $agreement->order_id,
            'date' => now()->format('Y-m-d H:i:s'),
            'status' => 'RECEIVED',
            'currency' => 'LKR',
            'amount' => 2990.0,
        ];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $paymentsBySubscription
     */
    private function fakeApi(array $paymentsBySubscription): void
    {
        $fakes = ['sandbox.payhere.lk/merchant/v1/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 600])];
        foreach ($paymentsBySubscription as $subscriptionId => $payments) {
            $fakes['sandbox.payhere.lk/merchant/v1/subscription/'.$subscriptionId.'/payments'] = Http::response([
                'status' => 1,
                'msg' => 'Found payments',
                'data' => $payments,
            ]);
        }
        Http::fake($fakes);
    }

    private function outcome(string $paymentId): ?string
    {
        return PayHereNotification::query()->where('payhere_payment_id', $paymentId)->orderByDesc('id')->value('outcome');
    }
}
