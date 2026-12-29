<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Models\PayHereNotification;
use App\Domain\Billing\PayHere\PayHereSignature;
use App\Domain\Businesses\Services\BusinessContext;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Billing\Concerns\InteractsWithPayHere;
use Tests\TestCase;

/**
 * notify_url security: signature, merchant, amount/currency binding, replay,
 * malformed input, unknown statuses, and no card data / secrets persisted.
 */
class PayHereNotificationSecurityTest extends TestCase
{
    use InteractsWithPayHere;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configurePayHere();
    }

    public function test_valid_signed_authorization_activates_exactly_once(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $fields = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => '320000011']);

        $this->postNotify($fields)->assertOk()->assertSee('ok');
        $this->postNotify($fields)->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(1, PayHereNotification::query()->count());
        $this->assertSame(1, BillingCreditAllocation::query()->count());
        $agreement->refresh();
        $this->assertSame(PayHereAgreementStatus::Active, $agreement->status);
        $this->assertSame('4200000001', $agreement->payhere_subscription_id);
    }

    public function test_invalid_signature_is_rejected_and_not_stored(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['md5sig' => str_repeat('A', 32)]))
            ->assertForbidden();

        // Signature computed with the wrong secret.
        $forged = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2');
        $forged['md5sig'] = $this->payHereSignature($agreement->order_id, '2990.00', 'LKR', '2', self::TEST_MERCHANT_ID, 'attacker-guess');
        $this->postNotify($forged)->assertForbidden();

        $this->assertSame(0, PayHereNotification::query()->count());
        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(PayHereAgreementStatus::PendingAuthorization, $agreement->refresh()->status);
    }

    public function test_signature_covers_status_so_failure_cannot_be_turned_into_success(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $failed = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '-2');
        $tampered = array_merge($failed, ['status_code' => '2']);

        $this->postNotify($tampered)->assertForbidden();
        $this->assertSame(0, BillingSubscription::query()->count());
    }

    public function test_wrong_merchant_is_rejected(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['merchant_id' => '1288888']))
            ->assertForbidden();

        $this->assertSame(0, BillingSubscription::query()->count());
    }

    public function test_amount_and_currency_mismatch_are_rejected_and_flagged(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        foreach ([['payhere_amount' => '1.00'], ['payhere_amount' => '5980.00'], ['payhere_currency' => 'USD']] as $i => $override) {
            $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', $override + ['payment_id' => 'PAYMM'.$i]))
                ->assertOk();
        }

        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(3, PayHereNotification::query()->where('outcome', PayHereNotification::OUTCOME_REJECTED)->count());
        $agreement->refresh();
        $this->assertTrue($agreement->requires_admin_action);
        $this->assertSame(PayHereAgreementStatus::PendingAuthorization, $agreement->status);
    }

    public function test_subscription_id_mismatch_is_rejected(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['payment_id' => 'P1']))->assertOk();
        $this->travel(29)->days();

        $this->postNotify($this->notification($agreement, 'RECURRING_INSTALLMENT_SUCCESS', '2', [
            'payment_id' => 'P2',
            'subscription_id' => '4299999999',
        ]))->assertOk();

        $this->assertSame(1, BillingSubscription::query()->count());
        $this->assertSame(PayHereNotification::OUTCOME_REJECTED, PayHereNotification::query()->where('payhere_payment_id', 'P2')->value('outcome'));
    }

    public function test_unknown_order_is_recorded_rejected_and_admins_notified(): void
    {
        User::factory()->platformAdmin()->create(['email' => 'ops@payhere.test']);
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $fields = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2', ['order_id' => 'SLRUNKNOWN1']);

        $this->postNotify($fields)->assertOk();
        $this->postNotify($fields)->assertOk();

        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(1, PayHereNotification::query()->where('order_id', 'SLRUNKNOWN1')->where('outcome', 'rejected')->count());
        $this->assertSame(1, BillingNotification::query()->where('type', 'payhere_unknown_order')->count());
    }

    public function test_malformed_payloads_return_400(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $valid = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2');

        $cases = [
            array_diff_key($valid, ['md5sig' => true]),
            array_merge($valid, ['payhere_amount' => '2,990.00']),
            array_merge($valid, ['payhere_amount' => '2990.001']),
            array_merge($valid, ['order_id' => "SLR'; DROP TABLE x;--"]),
            array_merge($valid, ['status_code' => 'two']),
            array_merge($valid, ['md5sig' => 'not-a-hash']),
        ];

        foreach ($cases as $case) {
            $this->postNotify($case)->assertStatus(400);
        }

        $this->assertSame(0, PayHereNotification::query()->count());
    }

    public function test_unknown_status_and_message_type_are_never_success(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '7', ['payment_id' => 'U1']))->assertOk();
        $this->postNotify($this->notification($agreement, 'SOMETHING_NEW', '2', ['payment_id' => 'U2']))->assertOk();
        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '0', ['payment_id' => 'U3']))->assertOk();

        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(PayHereAgreementStatus::PendingAuthorization, $agreement->refresh()->status);
        $this->assertSame(PayHereNotification::OUTCOME_RECORDED, PayHereNotification::query()->where('payhere_payment_id', 'U1')->value('outcome'));
        $this->assertSame(PayHereNotification::OUTCOME_HELD, PayHereNotification::query()->where('payhere_payment_id', 'U2')->value('outcome'));
        $this->assertSame(PayHereNotification::OUTCOME_RECORDED, PayHereNotification::query()->where('payhere_payment_id', 'U3')->value('outcome'));
    }

    public function test_not_configured_returns_503_and_processes_nothing(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $fields = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2');
        config(['payhere.merchant_secret' => null]);

        $this->postNotify($fields)->assertStatus(503);
        $this->assertSame(0, BillingSubscription::query()->count());
    }

    public function test_notifications_still_processed_when_new_signups_disabled(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        config(['payhere.enabled' => false]);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2'))->assertOk();
        $this->assertSame(1, BillingSubscription::query()->count());
    }

    public function test_sandbox_notification_rejected_for_live_agreement(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user, ['environment' => 'live']);

        $this->postNotify($this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2'))->assertOk();

        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame('rejected', PayHereNotification::query()->value('outcome'));
    }

    public function test_card_data_and_signatures_are_not_persisted_or_logged(): void
    {
        Log::spy();
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $fields = $this->notification($agreement, 'AUTHORIZATION_SUCCESS', '2');

        $this->postNotify($fields)->assertOk();

        foreach (['card_no', 'card_holder_name', 'card_expiry', 'md5sig'] as $column) {
            $this->assertFalse(Schema::hasColumn('billing_payhere_notifications', $column));
            $this->assertFalse(Schema::hasColumn('billing_payhere_agreements', $column));
        }

        $dump = json_encode([
            PayHereNotification::query()->get()->toArray(),
            BillingSubscription::query()->get()->toArray(),
            BillingNotification::query()->get()->toArray(),
        ]);
        $this->assertStringNotContainsString('1292', $dump);
        $this->assertStringNotContainsString('K SILVA', $dump);
        $this->assertStringNotContainsString($fields['md5sig'], $dump);
        $this->assertStringNotContainsString(self::TEST_MERCHANT_SECRET, $dump);

        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($m) => str_contains((string) $m, self::TEST_MERCHANT_SECRET))]);
    }

    public function test_only_the_exact_notify_path_is_csrf_exempt(): void
    {
        $excluded = app(ValidateCsrfToken::class)->getExcludedPaths();

        $this->assertContains('integrations/payhere/notify', $excluded);
        foreach ($excluded as $path) {
            $this->assertStringNotContainsString('payhere/*', $path);
            $this->assertStringNotContainsString('billing/payhere', $path);
        }
    }

    public function test_notify_endpoint_is_rate_limited(): void
    {
        config(['payhere.notify_rate_limit_per_minute' => 2]);
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);
        $fields = $this->notification($agreement, 'AUTHORIZATION_FAILED', '-2');

        $this->postNotify($fields)->assertOk();
        $this->postNotify($fields)->assertOk();
        $this->postNotify($fields)->assertStatus(429);
    }

    public function test_browser_return_url_never_activates(): void
    {
        [$user, $business] = $this->ownerWithBusiness();
        $agreement = $this->pendingAgreement($business, $user);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('billing.payhere.return', [
                'order' => $agreement->order_id,
                'status_code' => '2',
                'payment_id' => '320000099',
            ]))
            ->assertOk()
            ->assertSee('does not activate anything by itself');

        $this->assertSame(0, BillingSubscription::query()->count());
        $this->assertSame(PayHereAgreementStatus::PendingAuthorization, $agreement->refresh()->status);
    }

    public function test_request_hash_matches_documented_formula(): void
    {
        $hash = app(PayHereSignature::class)->requestHash(self::TEST_MERCHANT_ID, 'SLRORDER1', '2990', 'LKR');
        $expected = strtoupper(md5(self::TEST_MERCHANT_ID.'SLRORDER1'.'2990.00'.'LKR'.strtoupper(md5(self::TEST_MERCHANT_SECRET))));

        $this->assertSame($expected, $hash);
    }
}
