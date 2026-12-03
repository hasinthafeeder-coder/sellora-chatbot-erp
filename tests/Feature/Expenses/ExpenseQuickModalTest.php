<?php

namespace Tests\Feature\Expenses;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3A — Expense quick-create/edit modal on the expenses index.
 *
 * Uses the same store/update endpoints, FormRequests, policies, and ExpenseService
 * as the full-page forms. ui_context=modal only affects post-save redirect UX.
 */
class ExpenseQuickModalTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_expenses_index_exposes_create_modal_with_full_page_fallback(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('id="expense-create-title"', false)
            ->assertSee('name="ui_context"', false)
            ->assertSee('value="modal"', false)
            ->assertSee('x-on:click.prevent="show()"', false)
            ->assertSee('href="'.route('expenses.create').'"', false)
            ->assertSee('sellora-dialog-open', false)
            ->assertSee('dataset.submitting', false);
    }

    public function test_expenses_index_exposes_edit_modal_with_full_page_fallback(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $expense = $this->createExpense($business, 'Modal Edit Target', '40.00');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('expenses.index'))
            ->assertOk()
            ->assertSee('id="expense-edit-'.$expense->id.'-title"', false)
            ->assertSee('href="'.route('expenses.edit', $expense).'"', false)
            ->assertSee('name="ui_expense_id"', false)
            ->assertSee('value="'.$expense->id.'"', false)
            ->assertSee('Modal Edit Target', false);
    }

    public function test_modal_create_persists_expense_and_returns_to_index(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->post(route('expenses.store'), [
                'description' => 'Modal Rent',
                'amount' => '12000.00',
                'occurred_on' => '2026-11-01',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('success', 'Expense recorded.');

        $expense = Expense::query()->where('description', 'Modal Rent')->first();
        $this->assertNotNull($expense);
        $this->assertSame($business->id, $expense->business_id);
        $this->assertSame('12000.00', (string) $expense->amount);
        $this->assertSame('LKR', $expense->currency);
        $this->assertSame($user->id, $expense->created_by_user_id);
    }

    public function test_modal_edit_updates_expense_and_returns_to_index(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $expense = $this->createExpense($business, 'Before Modal Edit', '55.00', '2026-09-01');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->put(route('expenses.update', $expense), [
                'description' => 'After Modal Edit',
                'amount' => '66.50',
                'occurred_on' => '2026-09-20',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_expense_id' => $expense->id,
            ])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHas('success', 'Expense updated.');

        $expense->refresh();
        $this->assertSame('After Modal Edit', $expense->description);
        $this->assertSame('66.50', (string) $expense->amount);
        $this->assertSame('2026-09-20', $expense->occurred_on?->format('Y-m-d'));
        $this->assertSame($business->id, $expense->business_id);
    }

    public function test_full_page_create_still_redirects_to_edit(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('expenses.store'), [
                'description' => 'Full Page Create',
                'amount' => '10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
            ]);

        $expense = Expense::query()->where('description', 'Full Page Create')->first();
        $this->assertNotNull($expense);
        $response->assertRedirect(route('expenses.edit', $expense));
    }

    public function test_modal_create_validation_errors_reopen_create_modal_with_old_input(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->post(route('expenses.store'), [
                'description' => '',
                'amount' => '',
                'occurred_on' => '',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHasErrors(['description', 'amount', 'occurred_on'])
            ->assertSessionHasInput('ui_context', 'modal');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->followingRedirects()
            ->post(route('expenses.store'), [
                'description' => '',
                'amount' => '',
                'occurred_on' => '',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertOk()
            ->assertSee('Could not save expense', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="expense-create-title"', false)
            ->assertSee('id="expense-create-description-error"', false);

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_modal_create_preserves_entered_values_after_amount_error(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->post(route('expenses.store'), [
                'description' => 'Kept Description',
                'amount' => '0',
                'occurred_on' => '2026-10-15',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHasErrors('amount')
            ->assertSessionHasInput([
                'description' => 'Kept Description',
                'occurred_on' => '2026-10-15',
                'ui_context' => 'modal',
            ]);

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_modal_edit_validation_errors_reopen_matching_edit_modal(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $expense = $this->createExpense($business, 'Editable', '20.00');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->put(route('expenses.update', $expense), [
                'description' => '',
                'amount' => '20.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_expense_id' => $expense->id,
            ])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHasErrors('description')
            ->assertSessionHasInput('ui_expense_id', (string) $expense->id);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('expenses.index'))
            ->followingRedirects()
            ->put(route('expenses.update', $expense), [
                'description' => '',
                'amount' => '20.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_expense_id' => $expense->id,
            ])
            ->assertOk()
            ->assertSee('Could not save expense', false)
            ->assertSee('id="expense-edit-'.$expense->id.'-title"', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="expense-edit-'.$expense->id.'-description-error"', false);

        $expense->refresh();
        $this->assertSame('Editable', $expense->description);
    }

    public function test_modal_create_rejects_forged_business_id(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('expenses.index'))
            ->post(route('expenses.store'), [
                'description' => 'Modal Forge',
                'amount' => '12.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'ui_context' => 'modal',
                'business_id' => $businessB->id,
            ])
            ->assertRedirect(route('expenses.index'))
            ->assertSessionHasErrors('business_id');

        $this->assertDatabaseMissing('expenses', [
            'description' => 'Modal Forge',
        ]);
        $this->assertSame(0, Expense::query()->where('business_id', $businessB->id)->count());
    }

    public function test_modal_edit_rejects_forged_business_id_without_retargeting(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $expense = $this->createExpense($businessA, 'Owned By A', '80.00');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('expenses.index'))
            ->put(route('expenses.update', $expense), [
                'description' => 'Owned By A',
                'amount' => '80.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_expense_id' => $expense->id,
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $expense->refresh();
        $this->assertSame($businessA->id, $expense->business_id);
        $this->assertSame('Owned By A', $expense->description);
        $this->assertSame(0, Expense::query()->where('business_id', $businessB->id)->count());
    }

    public function test_modal_cannot_edit_another_business_expense(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreign = $this->createExpense($businessB, 'Secret B Expense', '300.00');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('expenses.index'))
            ->put(route('expenses.update', $foreign), [
                'description' => 'Hijacked Modal',
                'amount' => '1.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_expense_id' => $foreign->id,
            ])
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame('Secret B Expense', $foreign->description);
        $this->assertSame($businessB->id, $foreign->business_id);
    }

    public function test_guest_cannot_use_modal_create_or_edit(): void
    {
        $business = $this->makeBusiness('Shop A', 'shop-a');
        $expense = $this->createExpense($business, 'Guest Target', '10.00');

        $this->post(route('expenses.store'), [
            'description' => 'Guest Modal',
            'amount' => '10.00',
            'occurred_on' => '2026-10-01',
            'ui_context' => 'modal',
        ])->assertRedirect(route('sign-in'));

        $this->put(route('expenses.update', $expense), [
            'description' => 'Guest Modal Edit',
            'amount' => '11.00',
            'occurred_on' => '2026-10-01',
            'ui_context' => 'modal',
            'ui_expense_id' => $expense->id,
        ])->assertRedirect(route('sign-in'));

        $this->assertDatabaseMissing('expenses', ['description' => 'Guest Modal']);
        $expense->refresh();
        $this->assertSame('Guest Target', $expense->description);
    }

    public function test_user_without_business_context_cannot_modal_create(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('expenses.store'), [
                'description' => 'No Context Modal',
                'amount' => '10.00',
                'occurred_on' => '2026-10-01',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertForbidden();

        $this->assertSame(0, Expense::query()->count());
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
