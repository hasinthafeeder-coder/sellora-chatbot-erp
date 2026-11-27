<?php

namespace Tests\Feature\Expenses;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Task 30 — Business-owned expenses: create/list/edit/deactivate, money, tenant isolation.
 *
 * Expense categories are not implemented: SELLORA_BUSINESS_RULES_V1 §13 does not
 * define them; §5.2 categories are product-catalogue only.
 */
class ExpenseTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_list_and_create_expenses(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('Expenses', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('expenses.store'), [
                'description' => 'Shop rent',
                'amount' => '15000.50',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $expense = Expense::query()->where('description', 'Shop rent')->first();
        $this->assertNotNull($expense);
        $this->assertSame($business->id, $expense->business_id);
        $this->assertSame('15000.50', (string) $expense->amount);
        $this->assertSame('LKR', $expense->currency);
        $this->assertSame('2026-10-01', $expense->occurred_on?->format('Y-m-d'));
        $this->assertTrue($expense->is_active);
        $this->assertSame($user->id, $expense->created_by_user_id);
    }

    public function test_create_requires_description_amount_and_date(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), [
                'description' => '',
                'amount' => '',
                'occurred_on' => '',
                'is_active' => '1',
            ])
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors(['description', 'amount', 'occurred_on']);

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_amount_must_be_positive_fixed_precision_decimal(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), [
                'description' => 'Invalid zero',
                'amount' => '0',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors('amount');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), [
                'description' => 'Invalid negative',
                'amount' => '-10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors('amount');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), [
                'description' => 'Too many decimals',
                'amount' => '10.123',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, Expense::query()->count());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('expenses.store'), [
                'description' => 'Utility bill',
                'amount' => '99.99',
                'occurred_on' => '2026-10-02',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $expense = Expense::query()->where('description', 'Utility bill')->first();
        $this->assertNotNull($expense);
        $this->assertSame('99.99', (string) $expense->amount);
    }

    public function test_list_shows_only_current_business_expenses(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->createExpense($businessA, 'Visible A Expense', '100.00');
        $this->createExpense($businessB, 'Hidden B Expense', '200.00');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('Visible A Expense', false)
            ->assertDontSee('Hidden B Expense', false);
    }

    public function test_authorized_member_can_edit_expense_details(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $expense = $this->createExpense($business, 'Editable Expense', '50.00', '2026-09-01');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.edit', $expense))
            ->assertOk()
            ->assertSee('Editable Expense', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('expenses.update', $expense), [
                'description' => 'Updated Expense',
                'amount' => '75.25',
                'occurred_on' => '2026-09-15',
                'is_active' => '1',
            ])
            ->assertRedirect(route('expenses.edit', $expense));

        $expense->refresh();
        $this->assertSame('Updated Expense', $expense->description);
        $this->assertSame('75.25', (string) $expense->amount);
        $this->assertSame('2026-09-15', $expense->occurred_on?->format('Y-m-d'));
        $this->assertTrue($expense->is_active);
        $this->assertSame($business->id, $expense->business_id);
    }

    public function test_authorized_member_can_deactivate_expense_without_hard_delete(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $expense = $this->createExpense($business, 'Deactivate Me', '40.00');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('expenses.deactivate', $expense))
            ->assertRedirect(route('expenses.index'));

        $expense->refresh();
        $this->assertFalse($expense->is_active);
        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'business_id' => $business->id,
            'description' => 'Deactivate Me',
            'is_active' => false,
        ]);
        $this->assertSame(1, Expense::query()->whereKey($expense->id)->count());
        $this->assertSame(1, DB::table('expenses')->where('id', $expense->id)->count());
    }

    public function test_member_cannot_view_edit_or_deactivate_another_business_expense(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreign = $this->createExpense($businessB, 'Secret B Expense', '300.00');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('expenses.edit', $foreign))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('expenses.update', $foreign), [
                'description' => 'Hijacked',
                'amount' => '1.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('expenses.deactivate', $foreign))
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame('Secret B Expense', $foreign->description);
        $this->assertSame('300.00', (string) $foreign->amount);
        $this->assertTrue($foreign->is_active);
        $this->assertSame($businessB->id, $foreign->business_id);
    }

    public function test_guest_is_redirected_to_authentication(): void
    {
        $this->get(route('expenses.index'))->assertRedirect(route('sign-in'));
        $this->get(route('expenses.create'))->assertRedirect(route('sign-in'));
        $this->post(route('expenses.store'), [
            'description' => 'Guest',
            'amount' => '10.00',
            'occurred_on' => '2026-10-01',
        ])->assertRedirect(route('sign-in'));
    }

    public function test_users_without_active_business_context_cannot_access_expenses(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('expenses.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('expenses.create'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('expenses.store'), [
                'description' => 'No Context',
                'amount' => '10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_inactive_membership_or_business_cannot_access_expenses(): void
    {
        $user = User::factory()->create();
        $inactiveBusiness = $this->makeBusiness('Inactive Co', 'inactive-co');
        $this->attach($user, $inactiveBusiness);
        $inactiveBusiness->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($inactiveBusiness))
            ->get(route('expenses.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($inactiveBusiness))
            ->post(route('expenses.store'), [
                'description' => 'Still Inactive',
                'amount' => '10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $activeBusiness = $this->makeBusiness('Active Co', 'active-co');
        $membership = $this->attach($user, $activeBusiness);
        $membership->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($activeBusiness))
            ->get(route('expenses.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($activeBusiness))
            ->post(route('expenses.store'), [
                'description' => 'Membership Inactive',
                'amount' => '10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_forged_business_id_cannot_create_or_transfer_ownership(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $expense = $this->createExpense($businessA, 'Owned By A', '80.00');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('expenses.store'), [
                'description' => 'Forged Create',
                'amount' => '12.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('expenses', [
            'description' => 'Forged Create',
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('expenses.update', $expense), [
                'description' => 'Owned By A',
                'amount' => '80.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $expense->refresh();
        $this->assertSame($businessA->id, $expense->business_id);
        $this->assertSame(0, Expense::query()->where('business_id', $businessB->id)->count());

        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), [
                'description' => 'Dual Forge',
                'amount' => '12.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors('business_id');

        $this->assertDatabaseMissing('expenses', [
            'description' => 'Dual Forge',
        ]);
        $this->assertSame(0, Expense::query()->where('business_id', $businessB->id)->count());
    }

    public function test_client_cannot_override_currency(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.create'))
            ->post(route('expenses.store'), [
                'description' => 'Currency Forge',
                'amount' => '25.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'currency' => 'USD',
            ])
            ->assertRedirect(route('expenses.create'))
            ->assertSessionHasErrors('currency');

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_platform_admin_without_membership_cannot_access_expenses(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Tenant Only', 'tenant-only');
        $expense = $this->createExpense($business, 'Tenant Expense', '55.00');

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.edit', $expense))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->post(route('expenses.store'), [
                'description' => 'Admin Bypass',
                'amount' => '10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('expenses', ['description' => 'Admin Bypass']);
        $this->assertTrue($admin->fresh()->isPlatformAdmin());
    }

    public function test_expense_belongs_to_business_foreign_key(): void
    {
        $business = $this->makeBusiness('FK Shop', 'fk-shop');
        $expense = $this->createExpense($business, 'FK Expense', '10.00');

        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'business_id' => $business->id,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        Expense::query()->create([
            'business_id' => 999_999_999,
            'description' => 'Orphan Expense',
            'amount' => '10.00',
            'currency' => 'LKR',
            'occurred_on' => '2026-10-01',
            'is_active' => true,
        ]);
    }

    public function test_create_form_defaults_date_in_business_timezone(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $business->update(['timezone' => 'Asia/Colombo']);

        $expected = now('Asia/Colombo')->toDateString();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.create'))
            ->assertOk()
            ->assertSee('value="'.$expected.'"', false)
            ->assertSee('Asia/Colombo', false);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness($name, $slug);
        $this->attach($user, $business);

        return [$user, $business];
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
    }

    private function attach(User $user, Business $business): BusinessMembership
    {
        return app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }

    private function createExpense(
        Business $business,
        string $description,
        string $amount,
        string $occurredOn = '2026-10-01',
    ): Expense {
        return Expense::query()->create([
            'business_id' => $business->id,
            'description' => $description,
            'amount' => $amount,
            'currency' => $business->currency ?: 'LKR',
            'occurred_on' => $occurredOn,
            'is_active' => true,
        ]);
    }
}
