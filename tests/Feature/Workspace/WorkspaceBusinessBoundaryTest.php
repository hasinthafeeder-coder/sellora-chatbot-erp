<?php

namespace Tests\Feature\Workspace;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Workspace tenant boundaries around business switching and scoped modules.
 */
class WorkspaceBusinessBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_business_a_cannot_read_or_mutate_business_b_resources(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Shop A', 'shop-a');
        $businessB = $this->makeBusiness('Shop B', 'shop-b');
        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $productB = Product::query()->create([
            'business_id' => $businessB->id,
            'name' => 'Secret B Product',
            'sku' => 'SEC-B-001',
            'description' => null,
            'is_active' => true,
        ]);
        $variantB = ProductVariant::query()->create([
            'product_id' => $productB->id,
            'name' => 'Default',
            'sku' => 'SEC-B-001-V1',
            'price' => '100.00',
            'cost_price' => '50.00',
            'is_available' => true,
        ]);
        $orderB = Order::query()->create([
            'business_id' => $businessB->id,
            'status' => OrderStatus::Draft,
            'currency' => 'LKR',
            'subtotal' => Money::of('100.00'),
            'total' => Money::of('100.00'),
            'customer_name' => 'Customer B',
        ]);
        $conversationB = Conversation::query()->create([
            'business_id' => $businessB->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('products.edit', $productB))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->put(route('products.update', $productB), [
                'name' => 'Hijacked',
                'sku' => 'SEC-B-001',
                'description' => null,
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('inventory.show', $variantB))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('orders.show', $orderB))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $businessA->id])
            ->getJson("/api/chat/conversations/{$conversationB->id}")
            ->assertForbidden();

        // Forged session selection for B must not establish foreign context.
        $this->flushHeaders();
        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->assertSame('Secret B Product', $productB->fresh()->name);
        $this->assertSame('Customer B', $orderB->fresh()->customer_name);
    }

    public function test_switching_context_changes_available_business_scoped_records(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Shop A', 'shop-a');
        $businessB = $this->makeBusiness('Shop B', 'shop-b');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);

        Product::query()->create([
            'business_id' => $businessA->id,
            'name' => 'Product From A',
            'sku' => 'FROM-A',
            'description' => null,
            'is_active' => true,
        ]);
        Product::query()->create([
            'business_id' => $businessB->id,
            'name' => 'Product From B',
            'sku' => 'FROM-B',
            'description' => null,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('Product From A', false)
            ->assertDontSee('Product From B', false);

        $this->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertRedirect(route('dashboard'));

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('Product From B', false)
            ->assertDontSee('Product From A', false);

        $this->get(route('conversations'))
            ->assertOk();
    }

    public function test_authenticated_users_without_business_context_get_empty_or_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No business membership', false)
            ->assertSee('No business selected', false);

        $this->actingAs($user)
            ->get(route('conversations'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('inventory.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('orders.index'))
            ->assertForbidden();
    }

    public function test_admin_access_boundary_remains_intact_after_switch_routes(): void
    {
        $member = User::factory()->create();
        $business = $this->makeBusiness('Tenant', 'tenant');
        $this->attach($member, $business);

        $this->actingAs($member)
            ->get(route('admin.landing'))
            ->assertForbidden();

        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.landing'))
            ->assertOk();

        $this->actingAs($admin)
            ->post(route('business.switch'), ['business_id' => $business->id])
            ->assertSessionHasErrors('business_id');

        $this->actingAs($admin)
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_client_business_id_header_cannot_bypass_membership_after_switch(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $businessA = $this->makeBusiness('Shop A', 'shop-a');
        $businessB = $this->makeBusiness('Shop B', 'shop-b');
        $this->attach($user, $businessA);
        $this->attach($other, $businessB);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $businessB->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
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
}
