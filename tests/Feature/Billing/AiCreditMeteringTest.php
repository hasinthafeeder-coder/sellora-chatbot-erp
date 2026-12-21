<?php

namespace Tests\Feature\Billing;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Enums\AiTokenUsageSource;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Services\AiGateway;
use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Enums\ProviderCostStatus;
use App\Domain\Billing\Models\AiProviderUsageAttempt;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingLowCreditNotification;
use App\Domain\Billing\Services\AiCreditMeteringService;
use App\Domain\Billing\Services\BillingProfitabilityService;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\CreditAllocationService;
use App\Domain\Billing\Services\FxRateService;
use App\Domain\Billing\Services\LowCreditNotificationService;
use App\Domain\Billing\Services\ModelRateCardService;
use App\Domain\Billing\Services\ProviderCostCalculator;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class AiCreditMeteringTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE = 'member';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sellora.billing.credit_metering_enabled' => true,
            'sellora.billing.credit_metering_enforcement' => true,
            'sellora.billing.ai_eligibility_enforcement' => false,
            'sellora.billing.credit_conversion_multiplier' => '2.2',
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.payment_topup_enabled' => false,
        ]);
    }

    public function test_provider_cost_times_multiplier_with_fx_and_half_up_rounding(): void
    {
        $this->seedRateCardAndFx();

        $calc = app(ProviderCostCalculator::class)->calculate('gemini', 'gemini-test', [
            'input_tokens' => 1_000_000,
            'output_tokens' => 500_000,
        ]);

        $this->assertSame(ProviderCostStatus::Estimated, $calc['provider_cost_status']);
        // input 1.00 + output 2.50 = 3.50 USD → ×300 = 1050.00 LKR → ×2.2 = 2310.00
        $this->assertSame('3.50', $calc['estimated_provider_cost']);
        $this->assertSame('1050.00', $calc['estimated_provider_cost_lkr']);
        $this->assertSame('2310.00', $calc['customer_credit_debit_lkr']);
        $this->assertSame('2.2', $calc['credit_conversion_multiplier']);
    }

    public function test_missing_rate_card_or_fx_marks_incomplete_and_does_not_fabricate_debit(): void
    {
        $calc = app(ProviderCostCalculator::class)->calculate('gemini', 'unknown-model', [
            'input_tokens' => 100,
            'output_tokens' => 50,
        ]);

        $this->assertSame(ProviderCostStatus::Incomplete, $calc['provider_cost_status']);
        $this->assertNull($calc['customer_credit_debit_lkr']);
        $this->assertSame('missing_rate_card', $calc['incomplete_reason']);

        $this->seedRateCardAndFx(seedFx: false);
        $calc2 = app(ProviderCostCalculator::class)->calculate('gemini', 'gemini-test', [
            'input_tokens' => 100,
            'output_tokens' => 50,
        ]);
        $this->assertSame(ProviderCostStatus::Incomplete, $calc2['provider_cost_status']);
        $this->assertSame('missing_fx_rule', $calc2['incomplete_reason']);
    }

    public function test_welcome_credits_once_expire_after_three_months_and_earliest_expiry_first(): void
    {
        $business = $this->makeBusiness();
        $credits = app(CreditAllocationService::class);
        $account = app(CreditAccountService::class);

        $first = $credits->allocateWelcomeCreditsOnce($business);
        $again = $credits->allocateWelcomeCreditsOnce($business);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, BillingCreditAllocation::query()->where('business_id', $business->id)->count());
        $this->assertSame('2000.00', (string) $first->original_amount);

        $expiresAt = CarbonImmutable::instance($first->expires_at);
        $this->assertTrue($expiresAt->greaterThan(now()->addMonths(2)));
        $this->assertTrue($expiresAt->lessThanOrEqualTo(now()->addMonths(3)->addDay()));

        // Second allocation expires sooner → consumed first.
        CarbonImmutable::setTestNow(now());
        $purchased = $credits->allocatePurchasedCredits(
            $business,
            '100.00',
            'pay_ref_1',
            'purchase:1',
        );
        $purchased->expires_at = now()->addDays(7);
        $purchased->save();

        $reservation = $account->reserve($business, '50.00', 'r1');
        $account->settle($business, $reservation, '50.00', 's1');

        $purchased->refresh();
        $first->refresh();
        $this->assertSame('50.00', (string) $purchased->remaining_amount);
        $this->assertSame('2000.00', (string) $first->remaining_amount);
    }

    public function test_purchased_credits_require_verified_payment_reference(): void
    {
        $business = $this->makeBusiness();

        $this->expectException(\InvalidArgumentException::class);
        app(CreditAllocationService::class)->allocatePurchasedCredits(
            $business,
            '500.00',
            '  ',
            'purchase:bad',
        );
    }

    public function test_reservation_settlement_release_and_no_negative_balance(): void
    {
        $business = $this->makeBusiness();
        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($business);
        $account = app(CreditAccountService::class);

        $reservation = $account->reserve($business, '100.00', 'res-a');
        $balance = $account->balance($business);
        $this->assertSame('2000.00', $balance['total_allocated']);
        $this->assertSame('1900.00', $balance['spendable']);
        $this->assertSame('1900.00', $balance['remaining']);
        $this->assertSame('100.00', $balance['reserved']);
        $this->assertSame('0.00', $balance['used']); // reservation is not settled usage

        $account->settle($business, $reservation, '40.00', 'settle-a');
        $balance = $account->balance($business);
        $this->assertSame('2000.00', $balance['total_allocated']);
        $this->assertSame('1960.00', $balance['spendable']);
        $this->assertSame('1960.00', $balance['remaining']);
        $this->assertSame('0.00', $balance['reserved']);
        $this->assertSame('40.00', $balance['used']);

        $this->assertGreaterThanOrEqual(0, Money::compare($balance['spendable'], Money::zero()));
    }

    public function test_tenant_billing_usage_shows_allocated_used_remaining_for_own_business_only(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = app(BusinessService::class)->create(['name' => 'Credit Shop A', 'slug' => 'credit-shop-a']);
        $businessB = app(BusinessService::class)->create(['name' => 'Credit Shop B', 'slug' => 'credit-shop-b']);
        app(BusinessService::class)->addMembership($businessA, $userA, self::ROLE);
        app(BusinessService::class)->addMembership($businessB, $userB, self::ROLE);

        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($businessA);
        app(CreditAllocationService::class)->allocateAdminAdjustment(
            $businessB,
            '750.00',
            'adj-b-only',
            'tenant B pool',
            User::factory()->platformAdmin()->create(),
        );

        $account = app(CreditAccountService::class);
        $reservation = $account->reserve($businessA, '100.00', 'usage-page-res');
        $account->settle($businessA, $reservation, '55.00', 'usage-page-settle');

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('data-testid="credit-balance-summary"', false)
            ->assertSee('data-testid="credit-total-allocated"', false)
            ->assertSee('2000.00 LKR', false)
            ->assertSee('data-testid="credit-used"', false)
            ->assertSee('55.00 LKR', false)
            ->assertSee('data-testid="credit-remaining"', false)
            ->assertSee('1945.00 LKR', false)
            ->assertDontSee('750.00 LKR', false)
            ->assertDontSee('Credit Shop B', false);

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('750.00 LKR', false)
            ->assertDontSee('2000.00 LKR', false)
            ->assertDontSee('Credit Shop A', false);

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-testid="dashboard-credit-balance"', false)
            ->assertSee('data-testid="dashboard-credit-used"', false)
            ->assertSee('55.00 LKR', false)
            ->assertSee('AI credit balance', false);
    }

    public function test_insufficient_credits_and_duplicate_usage_idempotency(): void
    {
        $this->seedRateCardAndFx(
            inputRate: '0.000001',
            outputRate: '0.000005',
            safeIn: 1_000_000,
            safeOut: 1_000_000,
        );

        $business = $this->makeBusiness();
        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $business,
            'sub-1',
            now()->subDay(),
            now()->addMonth(),
        );

        // Welcome 2000 already allocated; burn almost all so reservation cannot succeed.
        $account = app(CreditAccountService::class);
        $hold = $account->reserve($business, '1999.00', 'burn');
        $account->settle($business, $hold, '1999.00', 'burn-settle');

        $begin = app(AiCreditMeteringService::class)->beginAttempt(
            $business,
            'req-insufficient',
            'gemini',
            'gemini-test',
        );
        $this->assertFalse($begin['allowed']);
        $this->assertSame('insufficient_credits', $begin['code']);

        // Fresh business with enough credits; measured usage matches reservation ceilings.
        $business2 = $this->makeBusiness('Shop B', 'shop-b');
        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $business2,
            'sub-2',
            now()->subDay(),
            now()->addMonth(),
        );
        $this->seedRateCardAndFx(
            version: 'v2',
            inputRate: '0.01',
            outputRate: '0.02',
            safeIn: 10,
            safeOut: 5,
        );

        $usage = AiTokenUsage::providerReported(['input' => 10, 'output' => 5, 'total' => 15]);
        $gatewayResult = new \App\Domain\AI\Data\AiGatewayResult(
            text: 'ok',
            provider: 'gemini',
            model: 'gemini-test',
            usage: $usage,
            outcome: AiRequestOutcome::Success,
            requestId: 'req-dup',
            attemptCount: 1,
            durationMs: 10,
        );

        $metering = app(AiCreditMeteringService::class);
        $begin2 = $metering->beginAttempt($business2, 'req-dup', 'gemini', 'gemini-test');
        $this->assertTrue($begin2['allowed'], $begin2['reason'] ?? $begin2['code']);

        $a = $metering->completeSuccessfulAttempt(
            $business2,
            'attempt:req-dup',
            $gatewayResult,
            $begin2['reservation'],
        );
        $b = $metering->completeSuccessfulAttempt(
            $business2,
            'attempt:req-dup',
            $gatewayResult,
            $begin2['reservation'],
        );
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, AiProviderUsageAttempt::query()->where('business_id', $business2->id)->count());
        $this->assertNotNull($a->customer_credit_debit_lkr);
        $this->assertTrue(Money::compare((string) $a->customer_credit_debit_lkr, Money::zero()) > 0);
    }

    public function test_failed_attempt_releases_reservation_without_customer_debit(): void
    {
        $this->seedRateCardAndFx(
            inputRate: '0.01',
            outputRate: '0.02',
            safeIn: 10,
            safeOut: 5,
        );
        $business = $this->makeBusiness();
        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $business,
            'sub-fail',
            now()->subDay(),
            now()->addMonth(),
        );

        $metering = app(AiCreditMeteringService::class);
        $begin = $metering->beginAttempt($business, 'fail-1', 'gemini', 'gemini-test');
        $this->assertTrue($begin['allowed']);
        $this->assertNotNull($begin['reservation']);

        $attempt = $metering->completeFailedAttempt(
            $business,
            'attempt:fail-1',
            'gemini',
            'gemini-test',
            AiRequestOutcome::ProviderError->value,
            null,
            $begin['reservation'],
        );

        $this->assertFalse($attempt->billable_to_customer);
        $this->assertNull($attempt->customer_credit_debit_lkr);
        $balance = app(CreditAccountService::class)->balance($business);
        $this->assertSame('2000.00', $balance['spendable']);
    }

    public function test_gateway_blocks_expensive_call_when_credits_insufficient(): void
    {
        $this->seedRateCardAndFx(safeIn: 1_000_000, safeOut: 1_000_000);
        $business = $this->makeBusiness();
        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $business,
            'sub-gw',
            now()->subDay(),
            now()->addMonth(),
        );

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('complete')->never();
        $this->app->instance(AIProviderInterface::class, $provider);

        $gateway = app(AiGateway::class);

        try {
            $gateway->generate(new AiGatewayRequest(
                systemPrompt: 'sys',
                userMessage: 'hi',
                model: 'gemini-test',
                correlationId: 'blocked-1',
                businessId: (int) $business->id,
            ));
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Configuration, $e->outcome);
        }
    }

    public function test_low_credit_notification_is_deduplicated_per_cycle(): void
    {
        $business = $this->makeBusiness();
        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($business);

        // Consume 90%+
        $account = app(CreditAccountService::class);
        $res = $account->reserve($business, '1800.00', 'low1');
        $account->settle($business, $res, '1800.00', 'low1s');

        $svc = app(LowCreditNotificationService::class);
        $a = $svc->maybeNotify($business);
        $b = $svc->maybeNotify($business);
        $this->assertNotNull($a);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, BillingLowCreditNotification::query()->where('business_id', $business->id)->count());
    }

    public function test_profitability_excludes_welcome_credits_from_revenue_and_labels_net_incomplete(): void
    {
        $business = $this->makeBusiness();
        $admin = User::factory()->platformAdmin()->create();

        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $business,
            'sub-rev',
            now()->subDay(),
            now()->addMonth(),
            $admin,
            'offline_pay_1',
        );
        app(CreditAllocationService::class)->allocatePurchasedCredits(
            $business,
            '500.00',
            'verified_pay_2',
            'purchase:rev',
            $admin,
        );

        $summary = app(BillingProfitabilityService::class)->platformSummary(now()->subMonth(), now()->addDay());

        $this->assertSame('2990.00', $summary['recognized_subscription_revenue']['amount']);
        $this->assertSame('500.00', $summary['verified_prepaid_credit_purchase_revenue']['amount']);
        $this->assertSame('2000.00', $summary['promotional_welcome_credits_issued']['amount']);
        $this->assertFalse($summary['promotional_welcome_credits_issued']['is_revenue']);
        $this->assertSame('incomplete', $summary['estimated_net_profit']['status']);
        // Gross = 2990+500 - 0 provider cost = 3490
        $this->assertSame('3490.00', $summary['estimated_gross_contribution']['amount']);
    }

    public function test_tenant_cannot_read_other_tenant_or_admin_profitability(): void
    {
        $aUser = User::factory()->create();
        $bUser = User::factory()->create();
        $businessA = $this->makeBusiness('A Co', 'a-co');
        $businessB = $this->makeBusiness('B Co', 'b-co');
        app(BusinessService::class)->addMembership($businessA, $aUser, self::ROLE);
        app(BusinessService::class)->addMembership($businessB, $bUser, self::ROLE);

        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($businessB);

        $this->actingAs($aUser);
        app(BusinessContext::class)->activate($aUser, $businessA->id, request());

        $this->get(route('billing.usage'))
            ->assertOk()
            ->assertDontSee('B Co', false);

        $this->get(route('admin.billing.profitability.index'))
            ->assertForbidden();

        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)
            ->get(route('admin.billing.profitability.index'))
            ->assertOk()
            ->assertSee('Estimated net profit', false)
            ->assertSee('incomplete', false);
    }

    public function test_concurrent_reservations_cannot_overspend(): void
    {
        $business = $this->makeBusiness();
        app(CreditAllocationService::class)->allocateAdminAdjustment(
            $business,
            '100.00',
            'adj-1',
            'test pool',
            User::factory()->platformAdmin()->create(),
        );

        $account = app(CreditAccountService::class);
        $ok = 0;
        $fail = 0;

        // Simulate contention with sequential locked transactions (sqlite-safe).
        foreach (['c1', 'c2', 'c3'] as $key) {
            try {
                DB::transaction(function () use ($account, $business, $key, &$ok) {
                    $account->reserve($business, '60.00', $key);
                    $ok++;
                });
            } catch (\Throwable) {
                $fail++;
            }
        }

        $this->assertSame(1, $ok);
        $this->assertSame(2, $fail);
        $balance = $account->balance($business);
        $this->assertSame('40.00', $balance['spendable']);
        $this->assertTrue(Money::compare($balance['spendable'], Money::zero()) >= 0);
    }

    public function test_subscription_cancellation_preserves_access_until_period_end(): void
    {
        $business = $this->makeBusiness();
        $subs = app(SubscriptionBillingService::class);
        $subs->activatePaidPeriod($business, 'sub-cancel', now()->subDay(), now()->addDays(10));
        $subs->cancelAtPeriodEnd($business);

        $eval = $subs->evaluateEligibility($business);
        $this->assertTrue($eval['eligible']);
        $this->assertSame('cancelled_access_until_period_end', $eval['code']);
    }

    /**
     * @return array{business: Business, user: User}
     */
    private function makeBusiness(string $name = 'Meter Shop', string $slug = 'meter-shop'): Business
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::ROLE);

        return $business;
    }

    private function seedRateCardAndFx(
        bool $seedFx = true,
        string $version = 'v1',
        string $inputRate = '0.000001',
        string $outputRate = '0.000005',
        int $safeIn = 1000,
        int $safeOut = 500,
    ): void {
        app(ModelRateCardService::class)->createVersion([
            'version' => $version,
            'provider' => 'gemini',
            'model' => 'gemini-test',
            'currency' => 'USD',
            'input_token_rate' => $inputRate,
            'output_token_rate' => $outputRate,
            'safe_reservation_input_tokens' => $safeIn,
            'safe_reservation_output_tokens' => $safeOut,
            'effective_from' => now()->subDay(),
        ]);

        if ($seedFx) {
            app(FxRateService::class)->createVersion([
                'version' => 'fx-'.$version,
                'base_currency' => 'USD',
                'quote_currency' => 'LKR',
                'rate' => '300.00',
                'source' => 'test',
                'effective_from' => now()->subDay(),
            ]);
        }
    }
}
