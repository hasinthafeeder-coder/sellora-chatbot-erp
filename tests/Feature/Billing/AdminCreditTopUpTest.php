<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T4: platform admins add paid credits by hand, once per payment reference.
 */
class AdminCreditTopUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_adds_credits_to_one_business_only_and_it_is_audited(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->business('paid');
        $other = $this->business('other');

        $this->actingAs($admin)
            ->get(route('admin.businesses.credits.create', $business))
            ->assertOk()
            ->assertSee('data-testid="credit-top-up-form"', false);

        $this->submit($admin, $business, ['amount' => '2500.50', 'payment_reference' => '  boc  tx-77 ', 'note' => 'Bank slip checked'])
            ->assertRedirect(route('admin.businesses.credits.create', $business))
            ->assertSessionHasNoErrors();

        $allocation = BillingCreditAllocation::query()->sole();
        $this->assertSame($business->id, $allocation->business_id);
        $this->assertSame(CreditAllocationSource::Purchased, $allocation->source);
        $this->assertSame('2500.50', (string) $allocation->original_amount);
        $this->assertSame('BOC TX-77', $allocation->purchase_reference);
        $this->assertSame($admin->id, $allocation->allocated_by_user_id);

        $this->assertSame('2500.50', app(CreditAccountService::class)->balance($business)['spendable']);
        $this->assertSame('0.00', app(CreditAccountService::class)->balance($other)['spendable']);

        $audit = SecurityAuditEvent::query()->where('event_type', 'billing.admin_credit_top_up')->sole();
        $this->assertSame($admin->id, $audit->user_id);
        $this->assertSame($business->id, $audit->business_id);
        $this->assertSame('2500.50', $audit->metadata['amount_lkr']);
        $this->assertSame('BOC TX-77', $audit->metadata['payment_reference']);

        $this->actingAs($admin)
            ->get(route('admin.businesses.credits.create', $business))
            ->assertSee('BOC TX-77');
        $this->actingAs($admin)
            ->get(route('admin.businesses.credits.create', $other))
            ->assertDontSee('BOC TX-77');
    }

    public function test_a_payment_reference_works_once_across_all_tenants(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->business('first');
        $other = $this->business('second');

        $this->submit($admin, $business, ['payment_reference' => 'TX-1'])->assertSessionHasNoErrors();
        $this->submit($admin, $business, ['payment_reference' => ' tx-1 '])->assertSessionHasErrors('top_up');
        $this->submit($admin, $other, ['payment_reference' => 'tx-1'])->assertSessionHasErrors('top_up');

        $this->assertSame(1, BillingCreditAllocation::query()->count());
    }

    /**
     * @return array<string, array{array<string, string|null>, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'zero' => [['amount' => '0'], 'amount'],
            'negative' => [['amount' => '-10'], 'amount'],
            'three decimals' => [['amount' => '10.001'], 'amount'],
            'not a plain number' => [['amount' => '1e3'], 'amount'],
            'over the typo guard' => [['amount' => '100000.01'], 'amount'],
            'no reference' => [['payment_reference' => '   '], 'payment_reference'],
            'not confirmed' => [['payment_verified' => null], 'payment_verified'],
        ];
    }

    /**
     * @param  array<string, string|null>  $input
     */
    #[DataProvider('invalidInput')]
    public function test_invalid_input_adds_nothing(array $input, string $field): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->submit($admin, $this->business('invalid'), $input)->assertSessionHasErrors($field);

        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_tenant_members_and_guests_cannot_use_the_form(): void
    {
        $business = $this->business('member');
        $member = $business->memberships()->firstOrFail()->user;

        $this->post(route('admin.businesses.credits.store', $business), $this->input())->assertRedirect();
        $this->actingAs($member)->get(route('admin.businesses.credits.create', $business))->assertForbidden();
        $this->submit($member, $business)->assertForbidden();

        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    public function test_business_without_a_member_is_refused_cleanly(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create(['name' => 'Empty', 'slug' => 'empty']);

        $this->actingAs($admin)->get(route('admin.businesses.credits.create', $business))->assertOk()->assertSee('No billing owner');
        $this->submit($admin, $business)->assertSessionHasErrors('top_up');

        $this->assertSame(0, BillingCreditAllocation::query()->count());
    }

    /**
     * @param  array<string, string|null>  $input
     */
    private function submit(User $user, Business $business, array $input = [])
    {
        return $this->actingAs($user)
            ->from(route('admin.businesses.credits.create', $business))
            ->post(route('admin.businesses.credits.store', $business), $this->input($input));
    }

    /**
     * @param  array<string, string|null>  $input
     * @return array<string, string|null>
     */
    private function input(array $input = []): array
    {
        return $input + ['amount' => '1000', 'payment_reference' => 'TX-DEFAULT', 'payment_verified' => '1'];
    }

    private function business(string $slug): Business
    {
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, User::factory()->create(), 'member');

        return $business->refresh();
    }
}
