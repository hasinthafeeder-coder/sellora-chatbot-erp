<?php

namespace Tests\Feature\Admin;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Products\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * System Admin Portal access boundary.
 *
 * Platform capability is independent of BusinessMembership.role and must not
 * bypass BusinessContext or tenant isolation on workspace routes.
 */
class PlatformAdminAccessBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ROLE = 'member';

    /** Role label used only to prove membership.role never grants platform access. */
    private const MEMBERSHIP_LABEL_THAT_MUST_NOT_GRANT_PLATFORM = 'owner';

    public function test_guest_cannot_access_admin_and_follows_sign_in_redirect(): void
    {
        $this->get('/admin')
            ->assertRedirect(route('admin.sign-in'));

        $this->get(route('admin.landing'))
            ->assertRedirect(route('admin.sign-in'));
    }

    public function test_authenticated_ordinary_tenant_member_receives_forbidden_at_admin(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Tenant Shop',
            'slug' => 'tenant-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TENANT_ROLE);

        $this->assertFalse($user->isPlatformAdmin());

        $this->actingAs($user)
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_explicit_platform_capability_can_access_admin_landing(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->assertTrue($admin->isPlatformAdmin());

        $this->actingAs($admin)
            ->get(route('admin.landing'))
            ->assertOk()
            ->assertSee('Sellora System Administration', false)
            ->assertSee('Tenant business directory', false);
    }

    public function test_tenant_membership_role_alone_cannot_grant_platform_access(): void
    {
        $user = User::factory()->create([
            'is_platform_admin' => false,
        ]);
        $business = app(BusinessService::class)->create([
            'name' => 'Role Label Shop',
            'slug' => 'role-label-shop',
        ]);
        app(BusinessService::class)->addMembership(
            $business,
            $user,
            self::MEMBERSHIP_LABEL_THAT_MUST_NOT_GRANT_PLATFORM,
        );

        $this->assertFalse($user->fresh()->isPlatformAdmin());

        $this->actingAs($user)
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_platform_authorization_does_not_bypass_tenant_membership_checks(): void
    {
        $platformOnly = User::factory()->platformAdmin()->create();

        $this->actingAs($platformOnly)
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($platformOnly)
            ->get(route('inventory.index'))
            ->assertForbidden();

        $this->actingAs($platformOnly)
            ->get(route('orders.index'))
            ->assertForbidden();

        $member = User::factory()->create();
        $businessA = app(BusinessService::class)->create([
            'name' => 'Business A',
            'slug' => 'business-a',
        ]);
        $businessB = app(BusinessService::class)->create([
            'name' => 'Business B',
            'slug' => 'business-b',
        ]);
        app(BusinessService::class)->addMembership($businessA, $member, self::TENANT_ROLE);

        $platformAndMember = User::factory()->platformAdmin()->create();
        app(BusinessService::class)->addMembership($businessA, $platformAndMember, self::TENANT_ROLE);

        $this->actingAs($platformAndMember)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($platformAndMember)
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $businessB->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($member)
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_admin_landing_does_not_expose_tenant_records_or_privileged_configuration(): void
    {
        $secretBusinessName = 'Hidden Tenant Acme Corp ZX9';
        $secretProductName = 'Secret Catalog Widget QK7';
        $secretSku = 'SKU-SECRET-QK7';

        $tenantUser = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $secretBusinessName,
            'slug' => 'hidden-tenant-acme',
        ]);
        app(BusinessService::class)->addMembership($business, $tenantUser, self::TENANT_ROLE);

        Product::query()->create([
            'business_id' => $business->id,
            'name' => $secretProductName,
            'sku' => $secretSku,
            'description' => 'Must not appear on admin landing',
            'is_active' => true,
        ]);

        $admin = User::factory()->platformAdmin()->create();

        $response = $this->actingAs($admin)->get(route('admin.landing'));

        $response->assertOk();
        $response->assertDontSee($secretBusinessName, false);
        $response->assertDontSee($secretProductName, false);
        $response->assertDontSee($secretSku, false);
        $response->assertDontSee('GEMINI_API_KEY', false);
        $response->assertDontSee('DB_PASSWORD', false);
        $response->assertDontSee(route('products.index'), false);
        $response->assertDontSee(route('orders.index'), false);
        $response->assertDontSee('Workspace navigation', false);
    }

    public function test_platform_admin_with_tenant_membership_keeps_capabilities_separated(): void
    {
        $user = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Dual Capability Shop',
            'slug' => 'dual-capability-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TENANT_ROLE);

        $this->actingAs($user)
            ->get(route('admin.landing'))
            ->assertOk();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('products.index'))
            ->assertOk();
    }
}
