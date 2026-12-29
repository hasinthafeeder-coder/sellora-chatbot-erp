<?php

namespace Tests\Feature\Admin;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Product;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Task 18 — System Admin tenant directory and account status.
 *
 * Platform capability is independent of BusinessMembership.role.
 * Status actions mutate only businesses.is_active and must not cascade.
 */
class TenantBusinessDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ROLE = 'member';

    public function test_guest_cannot_access_directory_or_change_status(): void
    {
        $business = $this->makeBusiness('Guest Target', 'guest-target');

        $this->get(route('admin.businesses.index'))
            ->assertRedirect(route('admin.sign-in'));

        $this->post(route('admin.businesses.deactivate', $business))
            ->assertRedirect(route('admin.sign-in'));

        $this->post(route('admin.businesses.activate', $business))
            ->assertRedirect(route('admin.sign-in'));

        $this->assertTrue($business->fresh()->is_active);
    }

    public function test_authenticated_non_platform_user_receives_forbidden(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Member Shop', 'member-shop');
        app(BusinessService::class)->addMembership($business, $user, self::TENANT_ROLE);

        $this->actingAs($user)
            ->get(route('admin.businesses.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertForbidden();

        $this->assertTrue($business->fresh()->is_active);
    }

    public function test_platform_administrator_can_access_directory(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Directory Visible Co', 'directory-visible-co');

        $this->actingAs($admin)
            ->get(route('admin.businesses.index'))
            ->assertOk()
            ->assertSee('Tenant business directory', false)
            ->assertSee('Directory Visible Co', false)
            ->assertSee('Active', false);
    }

    public function test_directory_supports_name_search_and_empty_state(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $this->makeBusiness('Alpha Traders', 'alpha-traders');
        $this->makeBusiness('Beta Merchants', 'beta-merchants');

        $this->actingAs($admin)
            ->get(route('admin.businesses.index', ['q' => 'Alpha']))
            ->assertOk()
            ->assertSee('Alpha Traders', false)
            ->assertDontSee('Beta Merchants', false);

        $this->actingAs($admin)
            ->get(route('admin.businesses.index', ['q' => 'NoSuchBusinessZZZ']))
            ->assertOk()
            ->assertSee('No businesses found', false)
            ->assertSee('No businesses match this search.', false);
    }

    public function test_platform_administrator_can_deactivate_and_activate_business(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Toggle Shop', 'toggle-shop');

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertRedirect(route('admin.businesses.index'))
            ->assertSessionHas('success');

        $this->assertFalse($business->fresh()->is_active);

        $this->actingAs($admin)
            ->post(route('admin.businesses.activate', $business))
            ->assertRedirect(route('admin.businesses.index'))
            ->assertSessionHas('success');

        $this->assertTrue($business->fresh()->is_active);
    }

    public function test_repeated_status_actions_are_idempotent(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $business = $this->makeBusiness('Idempotent Shop', 'idempotent-shop');

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertRedirect(route('admin.businesses.index'));

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertRedirect(route('admin.businesses.index'))
            ->assertSessionHas('success');

        $this->assertFalse($business->fresh()->is_active);

        $this->actingAs($admin)
            ->post(route('admin.businesses.activate', $business))
            ->assertRedirect(route('admin.businesses.index'));

        $this->actingAs($admin)
            ->post(route('admin.businesses.activate', $business))
            ->assertRedirect(route('admin.businesses.index'))
            ->assertSessionHas('success');

        $this->assertTrue($business->fresh()->is_active);
    }

    public function test_invalid_identifiers_fail_safely(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->post('/admin/businesses/999999/deactivate')
            ->assertNotFound();

        $this->actingAs($admin)
            ->post('/admin/businesses/999999/activate')
            ->assertNotFound();

        $this->actingAs($admin)
            ->get('/admin/businesses/1/deactivate')
            ->assertMethodNotAllowed();
    }

    public function test_status_cannot_be_changed_through_mass_assignment_or_unprotected_endpoint(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $member = User::factory()->create();
        $business = $this->makeBusiness('Mass Assign Shop', 'mass-assign-shop');
        app(BusinessService::class)->addMembership($business, $member, self::TENANT_ROLE);

        $this->assertFalse(
            Route::has('admin.businesses.update'),
            'No generic business update route should exist for mass assignment.'
        );

        // GET /admin/businesses/{business} exists (detail page), so PUT is 405 — still no update endpoint.
        $status = $this->actingAs($member)
            ->put('/admin/businesses/'.$business->id, [
                'is_active' => false,
                'name' => 'Hijacked',
            ])
            ->getStatusCode();
        $this->assertContains($status, [404, 405]);

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $business), [
                'name' => 'Should Not Change',
                'slug' => 'should-not-change',
                'currency' => 'USD',
                'timezone' => 'UTC',
                'is_active' => true,
            ])
            ->assertRedirect(route('admin.businesses.index'));

        $fresh = $business->fresh();
        $this->assertFalse($fresh->is_active);
        $this->assertSame('Mass Assign Shop', $fresh->name);
        $this->assertSame('mass-assign-shop', $fresh->slug);
        $this->assertSame('LKR', $fresh->currency);
        $this->assertSame('Asia/Colombo', $fresh->timezone);
    }

    public function test_directory_does_not_expose_tenant_operational_or_private_data(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $tenant = User::factory()->create([
            'email' => 'secret-tenant@example.test',
            'password' => 'secret-password-value',
        ]);
        $business = $this->makeBusiness('Public Directory Name Co', 'public-directory-name-co');
        app(BusinessService::class)->addMembership($business, $tenant, self::TENANT_ROLE);

        Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Secret Product Name ZX9',
            'sku' => 'SKU-SECRET-ZX9',
            'description' => 'Private product description',
            'is_active' => true,
        ]);

        Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'external_id' => 'thread-secret-abc',
            'customer_name' => 'Secret Customer Name',
            'status' => 'ai_handling',
        ]);

        Order::query()->create([
            'business_id' => $business->id,
            'status' => OrderStatus::Draft,
            'currency' => 'LKR',
            'subtotal' => Money::of('100.00'),
            'total' => Money::of('100.00'),
            'customer_name' => 'Order Customer Secret',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.businesses.index'));

        $response->assertOk();
        $response->assertSee('Public Directory Name Co', false);
        $response->assertDontSee('Secret Product Name ZX9', false);
        $response->assertDontSee('SKU-SECRET-ZX9', false);
        $response->assertDontSee('Private product description', false);
        $response->assertDontSee('thread-secret-abc', false);
        $response->assertDontSee('Secret Customer Name', false);
        $response->assertDontSee('Order Customer Secret', false);
        $response->assertDontSee('secret-tenant@example.test', false);
        $response->assertDontSee('secret-password-value', false);
        $response->assertDontSee('GEMINI_API_KEY', false);
        $response->assertDontSee('DB_PASSWORD', false);
        $response->assertDontSee(route('products.index'), false);
        $response->assertDontSee(route('orders.index'), false);
        $response->assertDontSee(route('conversations'), false);
    }

    public function test_status_action_does_not_alter_admin_business_context_or_bypass_tenant_auth(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $businessA = $this->makeBusiness('Context A', 'context-a');
        $businessB = $this->makeBusiness('Context B', 'context-b');
        app(BusinessService::class)->addMembership($businessA, $admin, self::TENANT_ROLE);

        $this->actingAs($admin)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->post(route('admin.businesses.deactivate', $businessB))
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
        $this->assertFalse($businessB->fresh()->is_active);
        $this->assertTrue($businessA->fresh()->is_active);

        $this->actingAs($admin)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('products.index'))
            ->assertOk();

        $platformOnly = User::factory()->platformAdmin()->create();
        $this->actingAs($platformOnly)
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_deactivation_preserves_related_records_and_does_not_delete_business(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $member = User::factory()->create();
        $business = $this->makeBusiness('Preserve Shop', 'preserve-shop');
        $membership = app(BusinessService::class)->addMembership($business, $member, self::TENANT_ROLE);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'name' => 'Keep Product',
            'sku' => 'KEEP-1',
            'description' => null,
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'external_id' => 'preserve-thread',
            'status' => 'ai_handling',
        ]);

        $order = Order::query()->create([
            'business_id' => $business->id,
            'status' => OrderStatus::Draft,
            'currency' => 'LKR',
            'subtotal' => Money::of('50.00'),
            'total' => Money::of('50.00'),
            'customer_name' => 'Preserve Customer',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'name' => 'Preserve Shop',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('business_memberships', [
            'id' => $membership->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('conversations', [
            'id' => $conversation->id,
            'status' => 'ai_handling',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => OrderStatus::Draft->value,
        ]);
    }

    public function test_inactive_business_still_blocks_tenant_business_context(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $member = User::factory()->create();
        $active = $this->makeBusiness('Still Active', 'still-active');
        $target = $this->makeBusiness('Soon Inactive', 'soon-inactive');
        app(BusinessService::class)->addMembership($active, $member, self::TENANT_ROLE);
        app(BusinessService::class)->addMembership($target, $member, self::TENANT_ROLE);

        $this->actingAs($admin)
            ->post(route('admin.businesses.deactivate', $target))
            ->assertRedirect(route('admin.businesses.index'));

        $this->actingAs($member)
            ->withSession([BusinessContext::SESSION_KEY => $active->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $target->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($active->id, session(BusinessContext::SESSION_KEY));
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
    }
}
