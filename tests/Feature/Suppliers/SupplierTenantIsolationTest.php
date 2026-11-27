<?php

namespace Tests\Feature\Suppliers;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Suppliers\Models\Supplier;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Task 26 — Business-owned suppliers: CRUD, soft-deactivate, tenant isolation.
 */
class SupplierTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_list_and_create_suppliers(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('suppliers.index'))
            ->assertOk()
            ->assertSee('Suppliers', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('suppliers.store'), [
                'name' => 'Lanka Distributors',
                'phone' => '0112345678',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $supplier = Supplier::query()->where('name', 'Lanka Distributors')->first();
        $this->assertNotNull($supplier);
        $this->assertSame($business->id, $supplier->business_id);
        $this->assertSame('0112345678', $supplier->phone);
        $this->assertTrue($supplier->is_active);
    }

    public function test_create_requires_supplier_name(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('suppliers.create'))
            ->post(route('suppliers.store'), [
                'name' => '',
                'phone' => '0110000000',
                'is_active' => '1',
            ])
            ->assertRedirect(route('suppliers.create'))
            ->assertSessionHasErrors('name');

        $this->assertSame(0, Supplier::query()->count());
    }

    public function test_authorized_member_can_edit_supplier_details(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $supplier = $this->createSupplier($business, 'Editable Supplier', '0111111111');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('suppliers.edit', $supplier))
            ->assertOk()
            ->assertSee('Editable Supplier', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('suppliers.update', $supplier), [
                'name' => 'Updated Supplier',
                'phone' => '0112222222',
                'is_active' => '1',
            ])
            ->assertRedirect(route('suppliers.edit', $supplier));

        $supplier->refresh();
        $this->assertSame('Updated Supplier', $supplier->name);
        $this->assertSame('0112222222', $supplier->phone);
        $this->assertTrue($supplier->is_active);
    }

    public function test_authorized_member_can_deactivate_supplier_without_hard_delete(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $supplier = $this->createSupplier($business, 'Deactivate Me', '0113333333');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('suppliers.deactivate', $supplier))
            ->assertRedirect(route('suppliers.index'));

        $supplier->refresh();
        $this->assertFalse($supplier->is_active);
        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'business_id' => $business->id,
            'name' => 'Deactivate Me',
            'is_active' => false,
        ]);
        $this->assertSame(1, Supplier::query()->whereKey($supplier->id)->count());
        $this->assertSame(1, DB::table('suppliers')->where('id', $supplier->id)->count());
    }

    public function test_member_cannot_view_edit_or_deactivate_another_business_supplier(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreign = $this->createSupplier($businessB, 'Secret B Supplier', '0114444444');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('suppliers.edit', $foreign))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('suppliers.update', $foreign), [
                'name' => 'Hijacked',
                'phone' => '0110000000',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('suppliers.deactivate', $foreign))
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame('Secret B Supplier', $foreign->name);
        $this->assertSame('0114444444', $foreign->phone);
        $this->assertTrue($foreign->is_active);
        $this->assertSame($businessB->id, $foreign->business_id);
    }

    public function test_list_does_not_show_another_business_suppliers(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->createSupplier($businessA, 'Visible A Supplier', '0115555555');
        $this->createSupplier($businessB, 'Hidden B Supplier', '0116666666');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('suppliers.index'))
            ->assertOk()
            ->assertSee('Visible A Supplier', false)
            ->assertDontSee('Hidden B Supplier', false);
    }

    public function test_guest_is_redirected_to_authentication(): void
    {
        $this->get(route('suppliers.index'))->assertRedirect(route('sign-in'));
        $this->get(route('suppliers.create'))->assertRedirect(route('sign-in'));
        $this->post(route('suppliers.store'), ['name' => 'Guest'])->assertRedirect(route('sign-in'));
    }

    public function test_users_without_active_business_context_cannot_access_suppliers(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('suppliers.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('suppliers.create'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('suppliers.store'), [
                'name' => 'No Context',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Supplier::query()->count());
    }

    public function test_inactive_membership_or_business_cannot_access_suppliers(): void
    {
        $user = User::factory()->create();
        $inactiveBusiness = $this->makeBusiness('Inactive Co', 'inactive-co');
        $this->attach($user, $inactiveBusiness);
        $inactiveBusiness->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($inactiveBusiness))
            ->get(route('suppliers.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($inactiveBusiness))
            ->post(route('suppliers.store'), [
                'name' => 'Still Inactive',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $activeBusiness = $this->makeBusiness('Active Co', 'active-co');
        $membership = $this->attach($user, $activeBusiness);
        $membership->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($activeBusiness))
            ->get(route('suppliers.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($activeBusiness))
            ->post(route('suppliers.store'), [
                'name' => 'Membership Inactive',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Supplier::query()->count());
    }

    public function test_forged_business_id_cannot_create_or_transfer_ownership(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $supplier = $this->createSupplier($businessA, 'Owned By A', '0117777777');

        // Body business_id is treated as a BusinessContext selection hint; a
        // non-member forge is rejected before FormRequest (same as settings).
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('suppliers.store'), [
                'name' => 'Forged Create',
                'phone' => '0118888888',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('suppliers', [
            'name' => 'Forged Create',
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('suppliers.update', $supplier), [
                'name' => 'Owned By A',
                'phone' => '0117777777',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $supplier->refresh();
        $this->assertSame($businessA->id, $supplier->business_id);
        $this->assertSame(0, Supplier::query()->where('business_id', $businessB->id)->count());

        // Dual membership: prohibited ownership field must still block create.
        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('suppliers.create'))
            ->post(route('suppliers.store'), [
                'name' => 'Dual Forge',
                'phone' => '0118888888',
                'is_active' => '1',
                'business_id' => $businessB->id,
            ])
            ->assertRedirect(route('suppliers.create'))
            ->assertSessionHasErrors('business_id');

        $this->assertDatabaseMissing('suppliers', [
            'name' => 'Dual Forge',
        ]);
        $this->assertSame(0, Supplier::query()->where('business_id', $businessB->id)->count());
    }

    public function test_duplicate_phone_numbers_are_accepted_within_one_business(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $sharedPhone = '0119999999';

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('suppliers.store'), [
                'name' => 'Supplier One',
                'phone' => $sharedPhone,
                'is_active' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('suppliers.store'), [
                'name' => 'Supplier Two',
                'phone' => $sharedPhone,
                'is_active' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(2, Supplier::query()
            ->where('business_id', $business->id)
            ->where('phone', $sharedPhone)
            ->count());
    }

    public function test_platform_admin_without_membership_cannot_access_suppliers(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Tenant Only', 'tenant-only');
        $supplier = $this->createSupplier($business, 'Tenant Supplier', '0111010101');

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('suppliers.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('suppliers.edit', $supplier))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->post(route('suppliers.store'), [
                'name' => 'Admin Bypass',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('suppliers', ['name' => 'Admin Bypass']);
        $this->assertTrue($admin->fresh()->isPlatformAdmin());
    }

    public function test_supplier_belongs_to_business_foreign_key(): void
    {
        $business = $this->makeBusiness('FK Shop', 'fk-shop');
        $supplier = $this->createSupplier($business, 'FK Supplier', '0111212121');

        $this->assertDatabaseHas('suppliers', [
            'id' => $supplier->id,
            'business_id' => $business->id,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        Supplier::query()->create([
            'business_id' => 999_999_999,
            'name' => 'Orphan Supplier',
            'phone' => null,
            'is_active' => true,
        ]);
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

    private function createSupplier(Business $business, string $name, ?string $phone = null): Supplier
    {
        return Supplier::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => true,
        ]);
    }
}
