<?php

namespace Tests\Feature\Sales;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 32 Phase E — Sales = confirmed AND fully fulfilled orders (Decision 10).
 */
class SalesWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_guest_is_redirected_from_sales(): void
    {
        $this->get(route('sales'))->assertRedirect(route('sign-in'));
    }

    public function test_user_without_membership_is_forbidden(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('sales'))->assertForbidden();
    }

    public function test_empty_state_when_no_completed_sales(): void
    {
        [$user, $business] = $this->memberWithBusiness('Empty Sales', 'empty-sales');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales'))
            ->assertOk()
            ->assertSee('Sales', false)
            ->assertSee('No completed sales yet', false)
            ->assertDontSee('Coming later', false);
    }

    public function test_confirmed_but_unfulfilled_and_partial_orders_are_not_listed(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a');
        $this->seedStock($business, $variant, 50, 'sw-open-a');

        $draft = $this->draft($business, $user, $variant, 1, 'sw-draft');
        $unfulfilled = $this->confirmed($business, $user, $variant, 2, 'sw-unfulfilled');
        $partial = $this->confirmed($business, $user, $variant, 4, 'sw-partial');
        $this->fulfil($business, $partial, $user, 1, 'sw-partial-b1');
        $done = $this->confirmed($business, $user, $variant, 3, 'sw-done');
        $this->fulfil($business, $done, $user, 3, 'sw-done-b1');

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales'))
            ->assertOk()
            ->assertSee('#'.$done->id, false)
            ->assertSee('Fulfilled (approx.)', false);

        $html = $response->getContent();
        $this->assertStringNotContainsString('href="'.route('sales.show', $draft).'"', $html);
        $this->assertStringNotContainsString('href="'.route('sales.show', $unfulfilled).'"', $html);
        $this->assertStringNotContainsString('href="'.route('sales.show', $partial).'"', $html);
        $this->assertStringContainsString('href="'.route('sales.show', $done).'"', $html);
    }

    public function test_second_batch_completing_an_order_lists_it_and_shows_payment_and_items(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop B', 'shop-b');
        $this->seedStock($business, $variant, 50, 'sw-open-b');

        $order = $this->confirmed($business, $user, $variant, 5, 'sw-two-batch');
        $this->fulfil($business, $order, $user, 2, 'sw-two-batch-1');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales'))
            ->assertOk()
            ->assertDontSee('href="'.route('sales.show', $order).'"', false);

        $this->fulfil($business, $order->fresh(), $user, 3, 'sw-two-batch-2');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales'))
            ->assertOk()
            ->assertSee('href="'.route('sales.show', $order).'"', false)
            ->assertSee('Unpaid', false)
            ->assertSee('500.00', false);
    }

    public function test_cross_tenant_sales_are_isolated(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'iso-a');
        [, $businessB, $variantB, $userB] = $this->memberWithVariantAndUser('Shop B', 'iso-b');
        $this->seedStock($businessA, $variantA, 10, 'iso-open-a');
        $this->seedStock($businessB, $variantB, 10, 'iso-open-b');

        $orderA = $this->confirmed($businessA, $userA, $variantA, 1, 'iso-order-a');
        $this->fulfil($businessA, $orderA, $userA, 1, 'iso-fulfil-a');
        $orderB = $this->confirmed($businessB, $userB, $variantB, 1, 'iso-order-b');
        $this->fulfil($businessB, $orderB, $userB, 1, 'iso-fulfil-b');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('sales'))
            ->assertOk()
            ->assertSee('href="'.route('sales.show', $orderA).'"', false)
            ->assertDontSee('href="'.route('sales.show', $orderB).'"', false);

        // Another tenant's completed sale is not reachable by id.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('sales.show', $orderB))
            ->assertForbidden();

        // A client-supplied foreign business id is never authorization (membership check fails closed).
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('sales', ['business_id' => $businessB->id]))
            ->assertForbidden();
    }

    public function test_show_redirects_to_order_for_completed_and_404s_for_unfulfilled(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Show Shop', 'show-shop');
        $this->seedStock($business, $variant, 10, 'show-open');

        $done = $this->confirmed($business, $user, $variant, 1, 'show-done');
        $this->fulfil($business, $done, $user, 1, 'show-done-b');
        $pending = $this->confirmed($business, $user, $variant, 1, 'show-pending');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales.show', $done))
            ->assertRedirect(route('orders.show', $done));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales.show', $pending))
            ->assertNotFound();
    }

    public function test_date_filter_uses_confirmed_at(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Date Shop', 'date-shop');
        $this->seedStock($business, $variant, 20, 'date-open');

        $old = $this->confirmed($business, $user, $variant, 1, 'date-old');
        $this->fulfil($business, $old, $user, 1, 'date-old-b');
        $recent = $this->confirmed($business, $user, $variant, 1, 'date-recent');
        $this->fulfil($business, $recent, $user, 1, 'date-recent-b');

        Order::query()->whereKey($old->id)->update(['confirmed_at' => '2026-01-10 06:00:00']);
        Order::query()->whereKey($recent->id)->update(['confirmed_at' => '2026-03-10 06:00:00']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales', ['from' => '2026-03-01', 'to' => '2026-03-31']))
            ->assertOk()
            ->assertSee('href="'.route('sales.show', $recent).'"', false)
            ->assertDontSee('href="'.route('sales.show', $old).'"', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales', ['from' => '2026-04-01', 'to' => '2026-04-30']))
            ->assertOk()
            ->assertSee('No completed sales match these filters', false);
    }

    public function test_payment_filter_and_invalid_input_validation(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Pay Shop', 'pay-shop');
        $this->seedStock($business, $variant, 20, 'pay-open');

        $unpaid = $this->confirmed($business, $user, $variant, 1, 'pay-unpaid');
        $this->fulfil($business, $unpaid, $user, 1, 'pay-unpaid-b');
        $paid = $this->confirmed($business, $user, $variant, 1, 'pay-paid');
        $this->fulfil($business, $paid, $user, 1, 'pay-paid-b');
        Order::query()->whereKey($paid->id)->update(['payment_status' => 'paid']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('sales', ['payment_status' => 'paid']))
            ->assertOk()
            ->assertSee('href="'.route('sales.show', $paid).'"', false)
            ->assertDontSee('href="'.route('sales.show', $unpaid).'"', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('sales'))
            ->get(route('sales', ['from' => 'not-a-date']))
            ->assertSessionHasErrors('from');
    }

    public function test_sales_route_is_read_only(): void
    {
        [$user, $business] = $this->memberWithBusiness('RO Shop', 'ro-shop');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('sales'))
            ->assertStatus(405);
    }

    private function draft(Business $business, User $user, ProductVariant $variant, int $qty, string $key): Order
    {
        return app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => $qty]],
            'user' => $user,
            'idempotency_key' => $key,
        ]);
    }

    private function confirmed(Business $business, User $user, ProductVariant $variant, int $qty, string $key): Order
    {
        $draft = $this->draft($business, $user, $variant, $qty, $key);

        return app(OrderService::class)->confirm($business, $draft, $user)->load('items');
    }

    private function fulfil(Business $business, Order $order, User $user, int $qty, string $key): void
    {
        $order->loadMissing('items');

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $order->items->first()->id, 'quantity' => $qty]],
            'idempotency_key' => $key,
        ]);
    }

    private function seedStock(Business $business, ProductVariant $variant, int $quantity, string $key): void
    {
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => $quantity,
            'idempotency_key' => $key,
        ]);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(string $name, string $slug): array
    {
        [$user, $business, $variant] = $this->memberWithVariantAndUser($name, $slug);

        return [$user, $business, $variant];
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant, 3: User}
     */
    private function memberWithVariantAndUser(string $name, string $slug): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROD-'.$slug,
            'name' => 'Test Product',
            'description' => null,
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'VAR-'.$slug,
            'name' => 'Default',
            'price' => '100.00',
            'cost_price' => '1.00',
            'is_available' => true,
        ]);

        return [$user, $business, $variant, $user];
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
