<?php

namespace Tests\Feature\Admin;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Platform-admin sidebar stays on /admin routes and must not expose tenant
 * workspace module URLs as navigation. Tenant users remain forbidden on admin.
 */
class AdminSidebarNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_ROLE = 'member';

    /**
     * @return list<string>
     */
    private function expectedAdminHrefs(): array
    {
        return [
            '/admin',
            '/admin/analytics',
            '/admin/businesses',
            '/admin/billing/enquiries',
            '/admin/billing/subscriptions',
            '/admin/billing/plans',
            '/admin/billing/assignments/create',
            '/admin/billing/usage',
            '/admin/billing/profitability',
            '/admin/billing/stripe',
        ];
    }

    /**
     * @return list<string>
     */
    private function expectedAdminLabels(): array
    {
        return [
            'Dashboard',
            'Analytics',
            'Businesses',
            'Sales enquiries',
            'Subscriptions & renewals',
            'Plans',
            'Assign plan',
            'Usage & ledger',
            'Credits & profitability',
            'Stripe health',
        ];
    }

    /**
     * @return list<string>
     */
    private function expectedAdminRouteNames(): array
    {
        return [
            'admin.landing',
            'admin.analytics.index',
            'admin.businesses.index',
            'admin.billing.enquiries.index',
            'admin.billing.subscriptions.index',
            'admin.billing.plans.index',
            'admin.billing.assignments.create',
            'admin.billing.usage.index',
            'admin.billing.profitability.index',
            'admin.billing.stripe.health',
        ];
    }

    public function test_platform_admin_sidebar_contains_admin_links_not_tenant_modules(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $response = $this->actingAs($admin)
            ->get(route('admin.landing'))
            ->assertOk();

        foreach ($this->expectedAdminHrefs() as $href) {
            $response->assertSee('href="'.$href.'"', false);
        }

        foreach ($this->expectedAdminLabels() as $label) {
            // Default escaping matches Blade {{ }} output (& → &amp;).
            $response->assertSee($label);
        }

        $response->assertSee('data-testid="admin-nav-landing"', false);
        $response->assertSee('data-testid="admin-nav-analytics"', false);
        $response->assertSee('data-testid="admin-nav-businesses"', false);
        $response->assertSee('data-testid="admin-nav-enquiries"', false);
        $response->assertSee('data-testid="admin-nav-subscriptions"', false);
        $response->assertSee('data-testid="admin-nav-plans"', false);
        $response->assertSee('data-testid="admin-nav-assignments"', false);
        $response->assertSee('data-testid="admin-nav-usage"', false);
        $response->assertSee('data-testid="admin-nav-profitability"', false);
        $response->assertSee('data-testid="admin-nav-stripe-health"', false);
        $response->assertSee('data-testid="admin-nav-group-overview"', false);
        $response->assertSee('data-testid="admin-nav-group-billing"', false);

        $response->assertSee('System administration navigation', false);
        $response->assertSee('Overview', false);
        $response->assertSee('Billing', false);
        $response->assertDontSee('Workspace navigation', false);
        $response->assertDontSee(route('products.index'), false);
        $response->assertDontSee(route('orders.index'), false);
        $response->assertDontSee(route('inventory.index'), false);
        $response->assertDontSee(route('customers.index'), false);
        $response->assertDontSee(route('integrations.feeder.show'), false);
    }

    public function test_tenant_member_cannot_access_admin_routes_linked_from_admin_nav(): void
    {
        $tenant = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => 'Tenant Boundary Shop',
            'slug' => 'tenant-boundary-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $tenant, self::MEMBER_ROLE);

        foreach ($this->expectedAdminRouteNames() as $routeName) {
            $this->actingAs($tenant)
                ->withSession([BusinessContext::SESSION_KEY => $business->id])
                ->get(route($routeName))
                ->assertForbidden();
        }
    }
}
