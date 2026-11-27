<?php

namespace Tests\Feature\Customers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Customers\Models\Customer;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Task 21B — Business-owned customers: CRUD, soft-deactivate, tenant isolation.
 */
class CustomerTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_list_and_create_customers(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('Customers', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('customers.store'), [
                'name' => 'Nimal Perera',
                'phone' => '0771234567',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $customer = Customer::query()->where('name', 'Nimal Perera')->first();
        $this->assertNotNull($customer);
        $this->assertSame($business->id, $customer->business_id);
        $this->assertSame('0771234567', $customer->phone);
        $this->assertTrue($customer->is_active);
    }

    public function test_authorized_member_can_edit_customer_details(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Editable Customer', '0711111111');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('customers.edit', $customer))
            ->assertOk()
            ->assertSee('Editable Customer', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('customers.update', $customer), [
                'name' => 'Updated Customer',
                'phone' => '0722222222',
                'is_active' => '1',
            ])
            ->assertRedirect(route('customers.edit', $customer));

        $customer->refresh();
        $this->assertSame('Updated Customer', $customer->name);
        $this->assertSame('0722222222', $customer->phone);
        $this->assertTrue($customer->is_active);
    }

    public function test_authorized_member_can_deactivate_customer_without_hard_delete(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $customer = $this->createCustomer($business, 'Deactivate Me', '0733333333');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('customers.deactivate', $customer))
            ->assertRedirect(route('customers.index'));

        $customer->refresh();
        $this->assertFalse($customer->is_active);
        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'business_id' => $business->id,
            'name' => 'Deactivate Me',
            'is_active' => false,
        ]);
        $this->assertSame(1, Customer::query()->whereKey($customer->id)->count());
        $this->assertSame(1, DB::table('customers')->where('id', $customer->id)->count());
    }

    public function test_member_cannot_view_edit_or_deactivate_another_business_customer(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreign = $this->createCustomer($businessB, 'Secret B Customer', '0744444444');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('customers.edit', $foreign))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('customers.update', $foreign), [
                'name' => 'Hijacked',
                'phone' => '0700000000',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('customers.deactivate', $foreign))
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame('Secret B Customer', $foreign->name);
        $this->assertSame('0744444444', $foreign->phone);
        $this->assertTrue($foreign->is_active);
        $this->assertSame($businessB->id, $foreign->business_id);
    }

    public function test_guest_is_redirected_to_authentication(): void
    {
        $this->get(route('customers.index'))->assertRedirect(route('sign-in'));
        $this->get(route('customers.create'))->assertRedirect(route('sign-in'));
        $this->post(route('customers.store'), ['name' => 'Guest'])->assertRedirect(route('sign-in'));
    }

    public function test_users_without_active_business_context_cannot_access_customers(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('customers.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('customers.create'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('customers.store'), [
                'name' => 'No Context',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_inactive_membership_or_business_cannot_access_customers(): void
    {
        $user = User::factory()->create();
        $inactiveBusiness = $this->makeBusiness('Inactive Co', 'inactive-co');
        $this->attach($user, $inactiveBusiness);
        $inactiveBusiness->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($inactiveBusiness))
            ->get(route('customers.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($inactiveBusiness))
            ->post(route('customers.store'), [
                'name' => 'Still Inactive',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $activeBusiness = $this->makeBusiness('Active Co', 'active-co');
        $membership = $this->attach($user, $activeBusiness);
        $membership->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($activeBusiness))
            ->get(route('customers.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($activeBusiness))
            ->post(route('customers.store'), [
                'name' => 'Membership Inactive',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Customer::query()->count());
    }

    public function test_forged_business_id_cannot_create_or_transfer_ownership(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $customer = $this->createCustomer($businessA, 'Owned By A', '0755555555');

        // Body business_id is treated as a BusinessContext selection hint; a
        // non-member forge is rejected before FormRequest (same as settings).
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('customers.store'), [
                'name' => 'Forged Create',
                'phone' => '0766666666',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('customers', [
            'name' => 'Forged Create',
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('customers.update', $customer), [
                'name' => 'Owned By A',
                'phone' => '0755555555',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $customer->refresh();
        $this->assertSame($businessA->id, $customer->business_id);
        $this->assertSame(0, Customer::query()->where('business_id', $businessB->id)->count());

        // Dual membership: prohibited ownership field must still block create.
        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('customers.create'))
            ->post(route('customers.store'), [
                'name' => 'Dual Forge',
                'phone' => '0766666666',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertRedirect(route('customers.create'))
            ->assertSessionHasErrors('business_id');

        $this->assertDatabaseMissing('customers', [
            'name' => 'Dual Forge',
        ]);
        $this->assertSame(0, Customer::query()->where('business_id', $businessB->id)->count());
    }

    public function test_duplicate_phone_numbers_are_accepted_within_one_business(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $sharedPhone = '0770000000';

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('customers.store'), [
                'name' => 'Customer One',
                'phone' => $sharedPhone,
                'is_active' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('customers.store'), [
                'name' => 'Customer Two',
                'phone' => $sharedPhone,
                'is_active' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(2, Customer::query()
            ->where('business_id', $business->id)
            ->where('phone', $sharedPhone)
            ->count());
    }

    public function test_platform_admin_without_membership_cannot_access_customers(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Tenant Only', 'tenant-only');
        $customer = $this->createCustomer($business, 'Tenant Customer', '0788888888');

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('customers.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('customers.edit', $customer))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->post(route('customers.store'), [
                'name' => 'Admin Bypass',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('customers', ['name' => 'Admin Bypass']);
        $this->assertTrue($admin->fresh()->isPlatformAdmin());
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
