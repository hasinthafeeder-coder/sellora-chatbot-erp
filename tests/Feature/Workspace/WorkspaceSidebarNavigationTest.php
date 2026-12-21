<?php

namespace Tests\Feature\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tenant workspace sidebar must reflect eligible business membership.
 *
 * Blade components do not inherit parent View composer data; WorkspaceComposer
 * must run for components.layout.sidebar so module links are not collapsed to
 * Dashboard-only for users who already have an active membership.
 */
class WorkspaceSidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_ROLE = 'member';

    /**
     * @return list<string>
     */
    private function expectedTenantModuleHrefs(): array
    {
        return [
            '/dashboard',
            '/sales',
            '/orders',
            '/customers',
            '/products',
            '/categories',
            '/inventory',
            '/purchases',
            '/suppliers',
            '/expenses',
            '/reports',
            '/chatbot',
            '/chatbot/follow-ups',
            '/conversations',
            '/settings',
            '/delivery-fees',
            '/integrations/feeder',
            '/integrations/commerce',
            '/integrations/meta-ads',
        ];
    }

    public function test_tenant_owner_with_active_membership_sees_workspace_module_links(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => 'Nav Owner Shop',
            'slug' => 'nav-owner-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::MEMBER_ROLE);

        $response = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('dashboard'))
            ->assertOk();

        foreach ($this->expectedTenantModuleHrefs() as $href) {
            $response->assertSee('href="'.$href.'"', false);
        }

        $response->assertDontSee('href="/admin"', false);
        $response->assertDontSee('href="/admin/businesses"', false);
        $response->assertDontSee('href="/admin/billing/plans"', false);
        $response->assertDontSee('System administration navigation', false);
    }

    public function test_zero_business_user_sidebar_shows_only_dashboard_link(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);

        $response = $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk();

        $response->assertSee('href="/dashboard"', false);
        $response->assertDontSee('href="/products"', false);
        $response->assertDontSee('href="/orders"', false);
        $response->assertDontSee('href="/inventory"', false);
        $response->assertDontSee('href="/customers"', false);
        $response->assertDontSee('href="/settings"', false);
        $response->assertDontSee('href="/integrations/feeder"', false);
    }

    public function test_inactive_membership_hides_module_links_and_routes_stay_forbidden(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => 'Inactive Membership Shop',
            'slug' => 'inactive-membership-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::MEMBER_ROLE, false);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="/dashboard"', false)
            ->assertDontSee('href="/products"', false);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_tenant_navigation_does_not_leak_foreign_business_and_routes_stay_isolated(): void
    {
        $owner = User::factory()->create(['is_platform_admin' => false]);
        $owned = app(BusinessService::class)->create([
            'name' => 'Owned Nav Business',
            'slug' => 'owned-nav-business',
        ]);
        app(BusinessService::class)->addMembership($owned, $owner, self::MEMBER_ROLE);

        $foreignOwner = User::factory()->create();
        $foreign = app(BusinessService::class)->create([
            'name' => 'Secret Foreign Nav Co',
            'slug' => 'secret-foreign-nav-co',
        ]);
        app(BusinessService::class)->addMembership($foreign, $foreignOwner, self::MEMBER_ROLE);

        $response = $this->actingAs($owner)
            ->withSession([BusinessContext::SESSION_KEY => $owned->id])
            ->get(route('dashboard'))
            ->assertOk();

        $response->assertSee('Owned Nav Business', false);
        $response->assertDontSee('Secret Foreign Nav Co', false);
        $response->assertSee('href="/products"', false);

        $this->actingAs($owner)
            ->withSession([BusinessContext::SESSION_KEY => $foreign->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($owner)
            ->get('/admin')
            ->assertForbidden();
    }
}
