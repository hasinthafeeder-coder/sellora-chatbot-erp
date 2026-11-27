<?php

namespace Tests\Feature\Business;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Task 20A — Business name settings via active BusinessContext.
 */
class BusinessSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_ROLE = 'member';

    public function test_guests_cannot_access_or_submit_settings(): void
    {
        $this->get(route('settings'))
            ->assertRedirect(route('sign-in'));

        $this->put(route('settings.update'), ['name' => 'Hijacked'])
            ->assertRedirect(route('sign-in'));
    }

    public function test_user_without_business_context_cannot_access_or_update_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('settings'))
            ->assertForbidden();

        $this->actingAs($user)
            ->put(route('settings.update'), ['name' => 'No Context'])
            ->assertForbidden();
    }

    public function test_active_member_can_view_active_business_settings(): void
    {
        [$user, $business] = $this->memberWithBusiness('Settings Shop', 'settings-shop');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('settings'))
            ->assertOk()
            ->assertSee('Settings', false)
            ->assertSee('Settings Shop', false)
            ->assertSee('settings-shop', false)
            ->assertSee('LKR', false)
            ->assertSee('Asia/Colombo', false)
            ->assertSee('Active', false)
            ->assertSee('name="name"', false);
    }

    public function test_active_member_can_update_business_name(): void
    {
        [$user, $business] = $this->memberWithBusiness('Original Name', 'original-name');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->put(route('settings.update'), ['name' => 'Renamed Shop'])
            ->assertRedirect(route('settings'))
            ->assertSessionHas('success');

        $business->refresh();
        $this->assertSame('Renamed Shop', $business->name);
        $this->assertSame('original-name', $business->slug);
        $this->assertSame('LKR', $business->currency);
        $this->assertSame('Asia/Colombo', $business->timezone);
        $this->assertTrue($business->is_active);
    }

    public function test_name_validation_rejects_empty_whitespace_and_overlong_values(): void
    {
        [$user, $business] = $this->memberWithBusiness('Valid Shop', 'valid-shop');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('settings'))
            ->put(route('settings.update'), ['name' => ''])
            ->assertRedirect(route('settings'))
            ->assertSessionHasErrors('name');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('settings'))
            ->put(route('settings.update'), ['name' => '   '])
            ->assertRedirect(route('settings'))
            ->assertSessionHasErrors('name');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('settings'))
            ->put(route('settings.update'), ['name' => str_repeat('a', 256)])
            ->assertRedirect(route('settings'))
            ->assertSessionHasErrors('name');

        $business->refresh();
        $this->assertSame('Valid Shop', $business->name);
    }

    public function test_extra_fields_cannot_change_protected_columns(): void
    {
        [$user, $business] = $this->memberWithBusiness('Locked Fields', 'locked-fields');
        $originalSlug = $business->slug;
        $originalCurrency = $business->currency;
        $originalTimezone = $business->timezone;

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('settings'))
            ->put(route('settings.update'), [
                'name' => 'Should Not Apply',
                'slug' => 'client-slug',
                'currency' => 'USD',
                'timezone' => 'UTC',
                'is_active' => false,
                'role' => 'owner',
                'is_platform_admin' => true,
                'business_id' => $business->id,
                'membership_id' => 999,
            ])
            ->assertRedirect(route('settings'))
            ->assertSessionHasErrors([
                'slug',
                'currency',
                'timezone',
                'is_active',
                'role',
                'is_platform_admin',
                'business_id',
                'membership_id',
            ]);

        $business->refresh();
        $user->refresh();

        $this->assertSame('Locked Fields', $business->name);
        $this->assertSame($originalSlug, $business->slug);
        $this->assertSame($originalCurrency, $business->currency);
        $this->assertSame($originalTimezone, $business->timezone);
        $this->assertTrue($business->is_active);
        $this->assertFalse($user->is_platform_admin);

        $membership = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->first();
        $this->assertNotNull($membership);
        $this->assertSame(self::MEMBER_ROLE, $membership->role);
    }

    public function test_cross_tenant_manipulation_cannot_update_another_business(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Shop A', 'shop-a');
        $businessB = $this->makeBusiness('Shop B', 'shop-b');
        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->put(route('settings.update'), ['name' => 'Hijacked B'])
            ->assertForbidden();

        $this->flushHeaders();
        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $businessB->id])
            ->put(route('settings.update'), ['name' => 'Hijacked Via Header'])
            ->assertForbidden();

        $this->flushHeaders();
        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->put(route('settings.update'), [
                'name' => 'Hijacked Via Body',
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $this->assertSame('Shop A', $businessA->fresh()->name);
        $this->assertSame('Shop B', $businessB->fresh()->name);
        $this->assertSame('shop-b', $businessB->fresh()->slug);
    }

    public function test_inactive_business_and_inactive_membership_cannot_use_settings(): void
    {
        $user = User::factory()->create();
        $inactiveBusiness = $this->makeBusiness('Inactive Co', 'inactive-co');
        $this->attach($user, $inactiveBusiness);
        $inactiveBusiness->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $inactiveBusiness->id])
            ->get(route('settings'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $inactiveBusiness->id])
            ->put(route('settings.update'), ['name' => 'Still Inactive'])
            ->assertForbidden();

        $this->assertSame('Inactive Co', $inactiveBusiness->fresh()->name);

        $activeBusiness = $this->makeBusiness('Active Co', 'active-co');
        $membership = $this->attach($user, $activeBusiness);
        $membership->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $activeBusiness->id])
            ->get(route('settings'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $activeBusiness->id])
            ->put(route('settings.update'), ['name' => 'Membership Inactive'])
            ->assertForbidden();

        $this->assertSame('Active Co', $activeBusiness->fresh()->name);
    }

    public function test_platform_admin_without_membership_cannot_bypass_via_settings(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Tenant Only', 'tenant-only');

        $this->actingAs($admin)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('settings'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $business->id])
            ->put(route('settings.update'), ['name' => 'Admin Bypass'])
            ->assertForbidden();

        $this->assertSame('Tenant Only', $business->fresh()->name);
        $this->assertTrue($admin->fresh()->isPlatformAdmin());
    }

    public function test_task_19a_creation_task_18_admin_switching_and_isolation_remain_intact(): void
    {
        $creator = User::factory()->create(['is_platform_admin' => false]);

        $this->actingAs($creator)
            ->post(route('businesses.store'), ['name' => 'Created Via Nineteen A'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $created = Business::query()->where('slug', 'created-via-nineteen-a')->first();
        $this->assertNotNull($created);
        $this->assertSame($created->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($creator)
            ->withSession([BusinessContext::SESSION_KEY => $created->id])
            ->get(route('settings'))
            ->assertOk()
            ->assertSee('Created Via Nineteen A', false);

        $other = User::factory()->create();
        $foreign = $this->makeBusiness('Foreign Shop', 'foreign-shop');
        $this->attach($other, $foreign);

        $second = $this->makeBusiness('Second Membership', 'second-membership');
        $this->attach($creator, $second);

        $this->actingAs($creator)
            ->withSession([BusinessContext::SESSION_KEY => $created->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $second->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame($second->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($creator)
            ->withSession([BusinessContext::SESSION_KEY => $second->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $foreign->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($second->id, session(BusinessContext::SESSION_KEY));

        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.businesses.index'))
            ->assertOk()
            ->assertSee('Tenant business directory', false)
            ->assertSee('Created Via Nineteen A', false);

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $created))
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertFalse($created->fresh()->is_active);

        $this->actingAs($admin)
            ->post(route('admin.businesses.activate', $created))
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertTrue($created->fresh()->is_active);
        $this->assertFalse(Route::has('admin.businesses.store'));
        $this->assertFalse(Route::has('admin.businesses.create'));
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
        return app(BusinessService::class)->addMembership($business, $user, self::MEMBER_ROLE);
    }
}
