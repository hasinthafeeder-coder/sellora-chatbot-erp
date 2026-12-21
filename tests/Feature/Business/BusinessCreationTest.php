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
 * Task 19A — Authenticated business creation via existing domain path.
 */
class BusinessCreationTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_ROLE = 'member';

    public function test_guests_cannot_access_or_submit_business_creation(): void
    {
        $this->get(route('businesses.create'))
            ->assertRedirect(route('sign-in'));

        $this->post(route('businesses.store'), ['name' => 'Guest Shop'])
            ->assertRedirect(route('sign-in'));

        $this->assertDatabaseCount('businesses', 0);
        $this->assertDatabaseCount('business_memberships', 0);
    }

    public function test_authenticated_user_can_create_business_through_http(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('businesses.create'))
            ->assertOk()
            ->assertSee('Create business', false)
            ->assertSee('name="name"', false);

        $this->actingAs($user)
            ->post(route('businesses.store'), ['name' => 'Colombo Crafts'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $business = Business::query()->where('slug', 'colombo-crafts')->first();
        $this->assertNotNull($business);
        $this->assertSame('Colombo Crafts', $business->name);
        $this->assertSame('LKR', $business->currency);
        $this->assertSame('Asia/Colombo', $business->timezone);
        $this->assertTrue($business->is_active);
    }

    public function test_business_and_membership_are_created_atomically_with_member_role(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('businesses.store'), ['name' => 'Atomic Shop']);

        $business = Business::query()->where('slug', 'atomic-shop')->first();
        $this->assertNotNull($business);

        $memberships = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->get();

        $this->assertCount(1, $memberships);
        $this->assertSame($user->id, $memberships->first()->user_id);
        $this->assertSame(self::MEMBER_ROLE, $memberships->first()->role);
        $this->assertTrue($memberships->first()->is_active);
    }

    public function test_session_receives_business_context_only_after_successful_creation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk();

        $this->assertNull(session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->post(route('businesses.store'), ['name' => 'Context Shop'])
            ->assertRedirect(route('dashboard'));

        $business = Business::query()->where('slug', 'context-shop')->first();
        $this->assertNotNull($business);
        $this->assertSame($business->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('products.index'))
            ->assertOk();
    }

    public function test_validation_errors_do_not_create_partial_records(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from(route('businesses.create'))
            ->post(route('businesses.store'), ['name' => ''])
            ->assertRedirect(route('businesses.create'))
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('businesses', 0);
        $this->assertDatabaseCount('business_memberships', 0);
        $this->assertNull(session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->from(route('businesses.create'))
            ->post(route('businesses.store'), ['name' => '!!!'])
            ->assertRedirect(route('businesses.create'))
            ->assertSessionHasErrors('name');

        $this->assertDatabaseCount('businesses', 0);
        $this->assertDatabaseCount('business_memberships', 0);
    }

    public function test_slug_collisions_are_handled_safely_without_partial_records(): void
    {
        $user = User::factory()->create();
        app(BusinessService::class)->create([
            'name' => 'Existing Shop',
            'slug' => 'shared-name',
        ]);

        $beforeBusinessCount = Business::query()->count();
        $beforeMembershipCount = BusinessMembership::query()->count();

        $this->actingAs($user)
            ->from(route('businesses.create'))
            ->post(route('businesses.store'), ['name' => 'Shared Name'])
            ->assertRedirect(route('businesses.create'))
            ->assertSessionHasErrors('name');

        $this->assertSame($beforeBusinessCount, Business::query()->count());
        $this->assertSame($beforeMembershipCount, BusinessMembership::query()->count());
        $this->assertDatabaseMissing('business_memberships', ['user_id' => $user->id]);
        $this->assertNull(session(BusinessContext::SESSION_KEY));
    }

    public function test_business_creation_does_not_grant_platform_administrator_privileges(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);

        $this->actingAs($user)
            ->post(route('businesses.store'), ['name' => 'Non Admin Shop'])
            ->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertFalse($user->is_platform_admin);
        $this->assertFalse($user->isPlatformAdmin());

        $this->actingAs($user)
            ->get(route('admin.businesses.index'))
            ->assertForbidden();
    }

    public function test_users_without_membership_cannot_access_tenant_operations_before_creation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('conversations'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('inventory.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('orders.index'))
            ->assertForbidden();
    }

    public function test_dashboard_shows_create_business_cta_for_users_without_memberships(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No business membership', false)
            ->assertSee('Create business', false)
            ->assertSee(route('businesses.create'), false)
            ->assertDontSee('Ask an administrator', false);
    }

    public function test_business_switching_and_tenant_isolation_remain_intact_after_creation(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $existing = app(BusinessService::class)->create([
            'name' => 'Existing Alpha',
            'slug' => 'existing-alpha',
        ]);
        app(BusinessService::class)->addMembership($existing, $user, self::MEMBER_ROLE);

        $foreign = app(BusinessService::class)->create([
            'name' => 'Foreign Beta',
            'slug' => 'foreign-beta',
        ]);
        app(BusinessService::class)->addMembership($foreign, $other, self::MEMBER_ROLE);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $existing->id])
            ->post(route('businesses.store'), ['name' => 'Created Gamma'])
            ->assertRedirect(route('dashboard'));

        $created = Business::query()->where('slug', 'created-gamma')->first();
        $this->assertNotNull($created);
        $this->assertSame($created->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $created->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $existing->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame($existing->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $existing->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $foreign->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($existing->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $foreign->id])
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_client_cannot_set_privileged_or_unauthorized_fields(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);

        $this->actingAs($user)
            ->from(route('businesses.create'))
            ->post(route('businesses.store'), [
                'name' => 'Locked Fields Shop',
                'slug' => 'client-slug',
                'currency' => 'USD',
                'timezone' => 'UTC',
                'is_active' => false,
                'role' => 'owner',
                'is_platform_admin' => true,
                'business_id' => 999,
            ])
            ->assertRedirect(route('businesses.create'))
            ->assertSessionHasErrors([
                'slug',
                'currency',
                'timezone',
                'is_active',
                'role',
                'is_platform_admin',
                'business_id',
            ]);

        $this->assertDatabaseMissing('businesses', ['name' => 'Locked Fields Shop']);
        $user->refresh();
        $this->assertFalse($user->is_platform_admin);
    }

    public function test_public_registration_creates_user_without_business_or_admin(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Signup User',
            'email' => 'signup-user@example.com',
            'password' => 'password-secret-1',
            'password_confirmation' => 'password-secret-1',
        ])->assertRedirect(route('businesses.create'));

        $user = User::query()->where('email', 'signup-user@example.com')->firstOrFail();
        $this->assertFalse($user->isPlatformAdmin());
        $this->assertSame(0, $user->businessMemberships()->count());
    }

    public function test_task_18_admin_directory_routes_remain_unchanged(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Admin Visible',
            'slug' => 'admin-visible',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.businesses.index'))
            ->assertOk()
            ->assertSee('Tenant business directory', false)
            ->assertSee('Admin Visible', false);

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertFalse($business->fresh()->is_active);

        $this->actingAs($admin)
            ->post(route('admin.businesses.activate', $business))
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertTrue($business->fresh()->is_active);
        $this->assertFalse(Route::has('admin.businesses.store'));
        $this->assertFalse(Route::has('admin.businesses.create'));
    }
}
