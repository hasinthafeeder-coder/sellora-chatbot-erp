<?php

namespace Tests\Feature\Customers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3B — Customer quick-create/edit modal on the customers index.
 *
 * Uses the same store/update endpoints, FormRequests, policies, and CustomerService
 * as the full-page forms. ui_context=modal only affects post-save redirect UX.
 */
class CustomerQuickModalTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_customers_index_exposes_create_modal_with_full_page_fallback(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('id="customer-create-title"', false)
            ->assertSee('name="ui_context"', false)
            ->assertSee('value="modal"', false)
            ->assertSee('x-on:click.prevent="show()"', false)
            ->assertSee('href="'.route('customers.create').'"', false)
            ->assertSee('sellora-dialog-open', false)
            ->assertSee('dataset.submitting', false);
    }

    public function test_customers_index_exposes_edit_modal_with_full_page_fallback(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Modal Edit Target', '0711111111');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('id="customer-edit-'.$customer->id.'-title"', false)
            ->assertSee('href="'.route('customers.edit', $customer).'"', false)
            ->assertSee('name="ui_customer_id"', false)
            ->assertSee('value="'.$customer->id.'"', false)
            ->assertSee('Modal Edit Target', false);
    }

    public function test_modal_create_persists_customer_and_returns_to_index(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->post(route('customers.store'), [
                'name' => 'Modal Customer',
                'phone' => '0771234567',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('success', 'Customer created.');

        $customer = Customer::query()->where('name', 'Modal Customer')->first();
        $this->assertNotNull($customer);
        $this->assertSame($business->id, $customer->business_id);
        $this->assertSame('0771234567', $customer->phone);
        $this->assertTrue($customer->is_active);
    }

    public function test_modal_edit_updates_customer_and_returns_to_index(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Before Modal Edit', '0710000001');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->put(route('customers.update', $customer), [
                'name' => 'After Modal Edit',
                'phone' => '0710000002',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $customer->id,
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('success', 'Customer updated.');

        $customer->refresh();
        $this->assertSame('After Modal Edit', $customer->name);
        $this->assertSame('0710000002', $customer->phone);
        $this->assertSame($business->id, $customer->business_id);
    }

    public function test_full_page_create_still_redirects_to_edit(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('customers.store'), [
                'name' => 'Full Page Create',
                'phone' => '0720000000',
                'is_active' => '1',
            ]);

        $customer = Customer::query()->where('name', 'Full Page Create')->first();
        $this->assertNotNull($customer);
        $response->assertRedirect(route('customers.edit', $customer));
    }

    public function test_modal_create_validation_errors_reopen_create_modal_with_old_input(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->post(route('customers.store'), [
                'name' => '',
                'phone' => '',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrors(['name'])
            ->assertSessionHasInput('ui_context', 'modal');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->followingRedirects()
            ->post(route('customers.store'), [
                'name' => '',
                'phone' => '',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertOk()
            ->assertSee('Could not save customer', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="customer-create-title"', false)
            ->assertSee('id="customer-create-name-error"', false);

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_modal_create_preserves_entered_values_after_name_error(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->post(route('customers.store'), [
                'name' => '',
                'phone' => '0779998888',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrors('name')
            ->assertSessionHasInput([
                'phone' => '0779998888',
                'ui_context' => 'modal',
            ]);

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_modal_edit_validation_errors_reopen_matching_edit_modal(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Editable', '0733333333');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->put(route('customers.update', $customer), [
                'name' => '',
                'phone' => '0733333333',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $customer->id,
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrors('name')
            ->assertSessionHasInput('ui_customer_id', (string) $customer->id);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->followingRedirects()
            ->put(route('customers.update', $customer), [
                'name' => '',
                'phone' => '0733333333',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $customer->id,
            ])
            ->assertOk()
            ->assertSee('Could not save customer', false)
            ->assertSee('id="customer-edit-'.$customer->id.'-title"', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="customer-edit-'.$customer->id.'-name-error"', false);

        $customer->refresh();
        $this->assertSame('Editable', $customer->name);
    }

    public function test_modal_create_rejects_forged_business_id(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('customers.index'))
            ->post(route('customers.store'), [
                'name' => 'Modal Forge',
                'phone' => '0701111111',
                'is_active' => '1',
                'ui_context' => 'modal',
                'business_id' => $businessB->id,
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrors('business_id');

        $this->assertDatabaseMissing('customers', [
            'name' => 'Modal Forge',
        ]);
        $this->assertSame(0, Customer::query()->where('business_id', $businessB->id)->count());
    }

    public function test_modal_edit_rejects_forged_business_id_without_retargeting(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $customer = $this->createCustomer($businessA, 'Owned By A', '0755555555');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('customers.index'))
            ->put(route('customers.update', $customer), [
                'name' => 'Owned By A',
                'phone' => '0755555555',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $customer->id,
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $customer->refresh();
        $this->assertSame($businessA->id, $customer->business_id);
        $this->assertSame('Owned By A', $customer->name);
        $this->assertSame(0, Customer::query()->where('business_id', $businessB->id)->count());
    }

    public function test_modal_cannot_edit_another_business_customer(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreign = $this->createCustomer($businessB, 'Secret B Customer', '0744444444');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('customers.index'))
            ->put(route('customers.update', $foreign), [
                'name' => 'Hijacked Modal',
                'phone' => '0700000000',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $foreign->id,
            ])
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame('Secret B Customer', $foreign->name);
        $this->assertSame($businessB->id, $foreign->business_id);
    }

    public function test_modal_rejects_tampered_ui_customer_id_for_foreign_record(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $owned = $this->createCustomer($businessA, 'Owned A', '0712121212');
        $foreign = $this->createCustomer($businessB, 'Foreign B', '0713131313');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('customers.index'))
            ->put(route('customers.update', $owned), [
                'name' => 'Owned A Updated',
                'phone' => '0712121212',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $foreign->id,
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('success', 'Customer updated.');

        $owned->refresh();
        $foreign->refresh();
        $this->assertSame('Owned A Updated', $owned->name);
        $this->assertSame($businessA->id, $owned->business_id);
        $this->assertSame('Foreign B', $foreign->name);
        $this->assertSame($businessB->id, $foreign->business_id);
    }

    public function test_guest_cannot_use_modal_create_or_edit(): void
    {
        $business = $this->makeBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Guest Target', '0799999999');

        $this->post(route('customers.store'), [
            'name' => 'Guest Modal',
            'phone' => '0701010101',
            'ui_context' => 'modal',
        ])->assertRedirect(route('sign-in'));

        $this->put(route('customers.update', $customer), [
            'name' => 'Guest Modal Edit',
            'phone' => '0701010102',
            'ui_context' => 'modal',
            'ui_customer_id' => $customer->id,
        ])->assertRedirect(route('sign-in'));

        $this->assertDatabaseMissing('customers', ['name' => 'Guest Modal']);
        $customer->refresh();
        $this->assertSame('Guest Target', $customer->name);
    }

    public function test_user_without_business_context_cannot_modal_create(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('customers.store'), [
                'name' => 'No Context Modal',
                'phone' => '0702020202',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertForbidden();

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_search_and_pagination_remain_compatible_with_modals(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        for ($i = 1; $i <= 16; $i++) {
            $this->createCustomer($business, sprintf('Customer %02d', $i), sprintf('07000000%02d', $i));
        }
        $this->createCustomer($business, 'Unique Needle', '0777777777');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('customers.index', ['q' => 'Needle']))
            ->assertOk()
            ->assertSee('Unique Needle', false)
            ->assertDontSee('Customer 01', false)
            ->assertSee('id="customer-create-title"', false)
            ->assertSee('name="ui_context"', false)
            ->assertSee('href="'.route('customers.create').'"', false);

        $pageTwo = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('customers.index', ['page' => 2]));

        $pageTwo->assertOk()
            ->assertSee('id="customer-create-title"', false)
            ->assertSee('href="'.route('customers.create').'"', false);

        $this->assertTrue(
            str_contains($pageTwo->getContent(), 'page=1')
            || str_contains($pageTwo->getContent(), 'Previous')
            || str_contains($pageTwo->getContent(), 'rel="prev"')
        );
    }

    public function test_modal_edit_preserves_existing_order_customer_link(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Linked Customer', '0766666666');

        $order = Order::query()->create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $customer->phone,
            'status' => OrderStatus::Draft,
            'currency' => $business->currency ?: 'LKR',
            'subtotal' => Money::of('0.00'),
            'total' => Money::of('0.00'),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('customers.index'))
            ->put(route('customers.update', $customer), [
                'name' => 'Linked Customer Renamed',
                'phone' => '0766666666',
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_customer_id' => $customer->id,
            ])
            ->assertRedirect(route('customers.index'));

        $customer->refresh();
        $order->refresh();
        $this->assertSame('Linked Customer Renamed', $customer->name);
        $this->assertSame($customer->id, $order->customer_id);
        $this->assertSame($business->id, $customer->business_id);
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

    private function createCustomer(Business $business, string $name, ?string $phone = null): Customer
    {
        return Customer::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => true,
        ]);
    }
}
