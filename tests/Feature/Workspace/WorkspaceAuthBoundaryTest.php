<?php

namespace Tests\Feature\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Workspace authentication boundary.
 *
 * Guests must not reach business workspace pages. Sign-in remains public for
 * guests; session-expired and privacy-policy remain public. Authenticated
 * members reach catalog, inventory, and orders through verified BusinessContext.
 */
class WorkspaceAuthBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    /**
     * @return list<string>
     */
    private function workspacePaths(): array
    {
        return [
            '/dashboard',
            '/conversations',
            '/sales',
            '/orders',
            '/products',
            '/products/create',
            '/categories',
            '/categories/create',
            '/inventory',
            '/purchases',
            '/purchases/1',
            '/suppliers',
            '/customers',
            '/customers/create',
            '/expenses',
            '/expenses/create',
            '/reports',
            '/settings',
        ];
    }

    public function test_guests_are_redirected_away_from_workspace_pages(): void
    {
        foreach ($this->workspacePaths() as $path) {
            $this->get($path)
                ->assertRedirect(route('sign-in'));
        }

        $this->get('/')
            ->assertOk()
            ->assertSee('BizBot by FeederGlobal', false);

        $this->get('/dashboard')
            ->assertRedirect(route('sign-in'));
    }

    public function test_sign_in_and_session_expired_pages_remain_public(): void
    {
        $this->get('/sign-in')
            ->assertOk()
            ->assertSee('Tenant Owner sign in', false)
            ->assertSee('name="email"', false);

        $this->get('/session-expired')
            ->assertOk()
            ->assertSee('Session expired', false);

        $this->get('/privacy-policy')
            ->assertOk()
            ->assertSee('Privacy Policy', false);

        $this->get('/terms-of-service')
            ->assertOk()
            ->assertSee('Terms of Service', false);
    }

    public function test_authenticated_member_can_open_workspace_and_business_modules(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Workspace Shop',
            'slug' => 'workspace-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk();

        $this->actingAs($user)
            ->get('/conversations')
            ->assertOk();

        // Members without an explicit session selection still resolve via
        // server-side active membership (never via a bare client business id).
        $this->actingAs($user)
            ->get('/products')
            ->assertOk();

        $this->actingAs($user)
            ->get('/categories')
            ->assertOk();

        $this->actingAs($user)
            ->get('/inventory')
            ->assertOk();

        $this->actingAs($user)
            ->get('/orders')
            ->assertOk();

        $this->actingAs($user)
            ->get('/customers')
            ->assertOk();

        $this->actingAs($user)
            ->get('/suppliers')
            ->assertOk();

        $this->actingAs($user)
            ->get('/purchases')
            ->assertOk();

        $this->actingAs($user)
            ->get('/expenses')
            ->assertOk();
    }

    public function test_catalog_routes_reject_authenticated_users_without_membership(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/conversations')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/products')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/categories')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/inventory')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/orders')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/customers')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/suppliers')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/purchases')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/expenses')
            ->assertForbidden();
    }

    public function test_login_then_workspace_catalog_inventory_orders_remain_authorized(): void
    {
        $user = User::factory()->create([
            'email' => 'workspace@example.com',
            'password' => Hash::make('secret-password'),
        ]);
        $business = app(BusinessService::class)->create([
            'name' => 'Auth Shop',
            'slug' => 'auth-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $this->post(route('sign-in.store'), [
            'email' => 'workspace@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('products.index'))->assertOk();
        $this->get(route('inventory.index'))->assertOk();
        $this->get(route('orders.index'))->assertOk();

        $this->assertSame($business->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_health_endpoint_remains_public(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('phase', 'ai-sales-proof-v0.1');
    }
}
