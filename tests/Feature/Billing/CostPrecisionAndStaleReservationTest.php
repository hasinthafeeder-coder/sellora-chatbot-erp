<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\CreditLedgerEntryType;
use App\Domain\Billing\Enums\CreditReservationStatus;
use App\Domain\Billing\Enums\ProviderCostStatus;
use App\Domain\Billing\Models\BillingCreditLedgerEntry;
use App\Domain\Billing\Models\BillingCreditReservation;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\CreditAllocationService;
use App\Domain\Billing\Services\FxRateService;
use App\Domain\Billing\Services\ModelRateCardService;
use App\Domain\Billing\Services\ProviderCostCalculator;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 0A fixes C (provider cost precision) and D (stale reservation cleanup).
 */
class CostPrecisionAndStaleReservationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sellora.billing.credit_conversion_multiplier' => '2.2',
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.reservation_expiry_grace_minutes' => 30,
        ]);
    }

    public function test_fractional_provider_cost_is_not_rounded_before_fx_and_multiplier(): void
    {
        $this->seedRateCard(inputRate: '0.0000012340');

        $calc = app(ProviderCostCalculator::class)->calculate('gemini', 'gemini-precision', [
            'input_tokens' => 1000,
        ]);

        // 0.001234 USD × 300 = 0.3702 LKR × 2.2 = 0.81444 → 0.81 (previously 0.00).
        $this->assertSame(ProviderCostStatus::Estimated, $calc['provider_cost_status']);
        $this->assertSame('0.00', $calc['estimated_provider_cost']);
        $this->assertSame('0.37', $calc['estimated_provider_cost_lkr']);
        $this->assertSame('0.81', $calc['customer_credit_debit_lkr']);
    }

    public function test_multi_component_cost_rounds_once_half_up(): void
    {
        $this->seedRateCard(inputRate: '0.0000010000', outputRate: '0.0000025000');

        // input 0.000333 + output 0.0019975 = 0.0023305 USD → ×300 = 0.69915 → ×2.2 = 1.53813
        $calc = app(ProviderCostCalculator::class)->calculate('gemini', 'gemini-precision', [
            'input_tokens' => 333,
            'output_tokens' => 799,
        ]);

        $this->assertSame('0.00', $calc['estimated_provider_cost']);
        $this->assertSame('0.70', $calc['estimated_provider_cost_lkr']);
        $this->assertSame('1.54', $calc['customer_credit_debit_lkr']);
    }

    public function test_lkr_rate_card_half_up_boundary(): void
    {
        $this->seedRateCard(currency: 'LKR', inputRate: '0.0025000000', seedFx: false);
        config(['sellora.billing.credit_conversion_multiplier' => '1']);

        // 1 token × 0.0025 = 0.0025 LKR → 0.00 ; 2 tokens = 0.005 → 0.01 (half-up)
        $one = app(ProviderCostCalculator::class)->calculate('gemini', 'gemini-precision', ['input_tokens' => 1]);
        $two = app(ProviderCostCalculator::class)->calculate('gemini', 'gemini-precision', ['input_tokens' => 2]);

        $this->assertSame('0.00', $one['customer_credit_debit_lkr']);
        $this->assertSame('0.01', $two['customer_credit_debit_lkr']);
    }

    public function test_stale_reservation_is_expired_and_credits_released(): void
    {
        $business = $this->makeBusiness();
        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($business);
        $account = app(CreditAccountService::class);

        $stale = $account->reserve($business, '100.00', 'stale-1');
        $fresh = $account->reserve($business, '40.00', 'fresh-1');
        $withinGrace = $account->reserve($business, '10.00', 'grace-1');

        DB::table('billing_credit_reservations')->where('id', $stale->id)->update(['expires_at' => now()->utc()->subHours(2)]);
        DB::table('billing_credit_reservations')->where('id', $withinGrace->id)->update(['expires_at' => now()->utc()->subMinutes(10)]);

        $this->assertSame('1850.00', $account->balance($business)['spendable']);

        $this->artisan('sellora:expire-stale-credit-reservations')->assertSuccessful();

        $stale->refresh();
        $this->assertSame(CreditReservationStatus::Expired, $stale->status);
        $this->assertSame('100.00', (string) $stale->released_amount);
        $this->assertSame('0.00', (string) $stale->settled_amount);
        $this->assertNotNull($stale->released_at);
        $this->assertSame(CreditReservationStatus::Reserved, $fresh->refresh()->status);
        $this->assertSame(CreditReservationStatus::Reserved, $withinGrace->refresh()->status);

        $balance = $account->balance($business);
        $this->assertSame('1950.00', $balance['spendable']);
        $this->assertSame('50.00', $balance['reserved']);
        $this->assertSame('0.00', $balance['used']);

        $this->assertSame(1, BillingCreditLedgerEntry::query()->where('idempotency_key', 'expire:'.$stale->id.':release')->count());
        $holdReleases = BillingCreditLedgerEntry::query()
            ->where('reservation_id', $stale->id)
            ->where('entry_type', CreditLedgerEntryType::Release)
            ->whereNotNull('allocation_id')
            ->sum('amount');
        $this->assertEquals(100.00, (float) $holdReleases);
    }

    public function test_cleanup_is_idempotent(): void
    {
        $business = $this->makeBusiness();
        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($business);
        $account = app(CreditAccountService::class);
        $stale = $account->reserve($business, '75.00', 'stale-2');
        DB::table('billing_credit_reservations')->where('id', $stale->id)->update(['expires_at' => now()->utc()->subHours(3)]);

        $this->assertSame(1, $account->expireStaleReservations());
        $entries = BillingCreditLedgerEntry::query()->count();

        $this->assertSame(0, $account->expireStaleReservations());
        $this->assertSame($entries, BillingCreditLedgerEntry::query()->count());
        $this->assertSame('2000.00', $account->balance($business)['spendable']);
    }

    public function test_late_settlement_after_expiry_does_not_debit(): void
    {
        $business = $this->makeBusiness();
        app(CreditAllocationService::class)->allocateWelcomeCreditsOnce($business);
        $account = app(CreditAccountService::class);
        $stale = $account->reserve($business, '60.00', 'stale-3');
        DB::table('billing_credit_reservations')->where('id', $stale->id)->update(['expires_at' => now()->utc()->subHours(3)]);
        $account->expireStaleReservations();

        $result = $account->settle($business, BillingCreditReservation::query()->findOrFail($stale->id), '30.00', 'late-settle');

        $this->assertSame(CreditReservationStatus::Expired, $result->status);
        $this->assertSame(0, BillingCreditLedgerEntry::query()->where('entry_type', CreditLedgerEntryType::Debit)->count());
        $balance = $account->balance($business);
        $this->assertSame('2000.00', $balance['spendable']);
        $this->assertSame('0.00', $balance['used']);
    }

    public function test_cleanup_command_is_scheduled(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('sellora:expire-stale-credit-reservations')
            ->assertSuccessful();
    }

    private function seedRateCard(
        string $currency = 'USD',
        string $inputRate = '0.0000010000',
        ?string $outputRate = null,
        bool $seedFx = true,
    ): void {
        app(ModelRateCardService::class)->createVersion([
            'version' => 'precision-v1',
            'provider' => 'gemini',
            'model' => 'gemini-precision',
            'currency' => $currency,
            'input_token_rate' => $inputRate,
            'output_token_rate' => $outputRate,
            'safe_reservation_input_tokens' => 1000,
            'safe_reservation_output_tokens' => 500,
            'effective_from' => now()->subDay(),
        ]);

        if ($seedFx) {
            app(FxRateService::class)->createVersion([
                'version' => 'fx-precision',
                'base_currency' => 'USD',
                'quote_currency' => 'LKR',
                'rate' => '300.00',
                'source' => 'test',
                'effective_from' => now()->subDay(),
            ]);
        }
    }

    private function makeBusiness(): Business
    {
        $business = app(BusinessService::class)->create(['name' => 'Precision Shop', 'slug' => 'precision-shop']);
        app(BusinessService::class)->addMembership($business, User::factory()->create(), 'member');

        return $business;
    }
}
