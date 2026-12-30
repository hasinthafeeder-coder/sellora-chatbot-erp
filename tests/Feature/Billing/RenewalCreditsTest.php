<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T4: every verified paid renewal adds the plan's credits exactly once.
 */
class RenewalCreditsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.renewal_credit_amount' => '1500.00',
            'sellora.billing.renewal_credit_expiry_months' => 3,
        ]);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));
    }

    public function test_first_payment_gives_welcome_credits_and_each_renewal_gives_renewal_credits(): void
    {
        $business = $this->business('shop');

        $this->pay($business, 'pay-1');
        $this->assertSame(0, $this->renewals($business)->count());

        $this->pay($business, 'pay-2');
        $this->pay($business, 'pay-3');

        $this->assertSame(['1500.00', '1500.00'], $this->renewals($business)->pluck('original_amount')->map(strval(...))->all());
        $balance = app(CreditAccountService::class)->balance($business);
        $this->assertSame('2000.00', $balance['welcome_remaining']);
        $this->assertSame('3000.00', $balance['renewal_remaining']);
        $this->assertSame('5000.00', $balance['spendable']);
    }

    public function test_retrying_the_same_payment_adds_nothing(): void
    {
        $business = $this->business('retry');
        $this->pay($business, 'pay-1');
        $this->pay($business, 'pay-2');
        $this->pay($business, 'pay-2');

        $this->assertSame(2, BillingSubscription::query()->count());
        $this->assertSame(1, $this->renewals($business)->count());
    }

    public function test_period_without_a_verified_payment_adds_no_renewal_credits(): void
    {
        $business = $this->business('unverified');
        $this->pay($business, 'pay-1');
        $end = app(SubscriptionBillingService::class)->paidThroughFor($business);

        app(SubscriptionBillingService::class)->activatePaidPeriod($business, 'free-period', $end, $end->addMonth());

        $this->assertSame(2, BillingSubscription::query()->count());
        $this->assertSame(0, $this->renewals($business)->count());
    }

    public function test_renewal_credits_expire_after_three_months(): void
    {
        $business = $this->business('expiry');
        $this->pay($business, 'pay-1');
        $this->pay($business, 'pay-2');

        $expiresAt = CarbonImmutable::instance($this->renewals($business)->sole()->expires_at);
        $this->assertTrue($expiresAt->equalTo(CarbonImmutable::parse('2027-05-01 06:00:00', 'UTC')), (string) $expiresAt);

        $this->travelTo($expiresAt->addMinute());
        $this->assertSame('0.00', app(CreditAccountService::class)->balance($business)['renewal_remaining']);
    }

    public function test_zero_amount_switches_renewal_credits_off(): void
    {
        config(['sellora.billing.renewal_credit_amount' => '0']);
        $business = $this->business('off');
        $this->pay($business, 'pay-1');
        $this->pay($business, 'pay-2');

        $this->assertSame(0, $this->renewals($business)->count());
    }

    public function test_renewal_of_one_tenant_never_credits_another(): void
    {
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $this->pay($businessA, 'a-1');
        $this->pay($businessB, 'b-1');

        // The same payment key on purpose: keys are separate per tenant.
        $this->pay($businessA, 'shared-key');

        $this->assertSame(1, $this->renewals($businessA)->count());
        $this->assertSame(0, $this->renewals($businessB)->count());
        $this->assertSame('2000.00', app(CreditAccountService::class)->balance($businessB)['spendable']);

        $this->pay($businessB, 'shared-key');
        $this->assertSame(1, $this->renewals($businessB)->count());
        $this->assertSame('3500.00', app(CreditAccountService::class)->balance($businessA)['spendable']);
    }

    private function pay(Business $business, string $key): BillingSubscription
    {
        return app(SubscriptionBillingService::class)->activateNextPaidPeriod(
            business: $business,
            idempotencyKey: $key,
            paidAmount: '2990.00',
            paidCurrency: 'LKR',
            paymentReference: 'ref-'.$key,
            paymentMethod: 'manual_bank_transfer',
        );
    }

    /**
     * @return Collection<int, BillingCreditAllocation>
     */
    private function renewals(Business $business)
    {
        return BillingCreditAllocation::query()
            ->where('business_id', $business->id)
            ->where('source', CreditAllocationSource::Renewal->value)
            ->orderBy('id')
            ->get();
    }

    private function business(string $slug): Business
    {
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, User::factory()->create(), 'member');

        return $business->refresh();
    }
}
