<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_create_and_view_draft_order(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '1990.50');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Orders', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('orders.store'), [
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 2],
                ],
                'customer_name' => 'Nimal',
                'idempotency_key' => 'order-create-1',
            ])
            ->assertRedirect();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame($business->id, $order->business_id);
        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertSame('3981.00', $order->total);
        $this->assertSame('Nimal', $order->customer_name);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Nimal', false)
            ->assertSee('3,981.00', false);
    }

    public function test_orders_are_isolated_across_businesses(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a', '100.00');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $order = app(OrderService::class)->createDraft($businessA, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $userA,
            'idempotency_key' => 'iso-a',
        ]);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('orders.index'))
            ->assertOk()
            ->assertDontSee('#'.$order->id, false);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('orders.show', $order))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('orders.show', $order))
            ->assertOk();
    }

    public function test_cross_business_variant_is_rejected(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB, $foreignVariant] = $this->memberWithVariant('Shop B', 'shop-b', '50.00');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('orders.create'))
            ->post(route('orders.store'), [
                'items' => [
                    ['product_variant_id' => $foreignVariant->id, 'quantity' => 1],
                ],
                'idempotency_key' => 'cross-variant',
            ])
            ->assertRedirect(route('orders.create'))
            ->assertSessionHasErrors('items');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    public function test_server_calculates_prices_and_totals_ignoring_client_values(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.25');

        // Client-supplied commercial fields are rejected (business_id is handled by
        // BusinessContext middleware as a selection hint and must not appear here).
        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('orders.create'))
            ->post(route('orders.store'), [
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 3],
                ],
                'total' => '1.00',
                'subtotal' => '1.00',
                'currency' => 'USD',
                'idempotency_key' => 'price-ignore',
            ])
            ->assertRedirect(route('orders.create'))
            ->assertSessionHasErrors([
                'total',
                'subtotal',
                'currency',
            ]);

        $this->assertSame(0, Order::query()->count());

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 3],
            ],
            'user' => $user,
            'idempotency_key' => 'price-server',
        ]);

        $this->assertSame('10.25', $order->items->first()->unit_price);
        $this->assertSame('30.75', $order->items->first()->line_total);
        $this->assertSame('30.75', $order->total);
        $this->assertSame($business->id, $order->business_id);
        $this->assertSame($business->currency, $order->currency);
    }

    public function test_historical_snapshots_survive_catalog_changes(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '500.00', 'SNAP-V1', 'Original');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'snap-1',
        ]);

        $product = $variant->product;
        $product->update(['name' => 'Renamed Product', 'sku' => 'NEW-SKU']);
        $variant->update([
            'name' => 'Renamed Variant',
            'sku' => 'SNAP-V1-NEW',
            'price' => '999.00',
        ]);

        $order->refresh()->load('items');
        $item = $order->items->first();

        $this->assertSame('Original', $item->product_name);
        $this->assertSame('Default', $item->variant_name);
        $this->assertSame('SNAP-V1', $item->sku);
        $this->assertSame('500.00', $item->unit_price);
        $this->assertSame('500.00', $order->total);
    }

    public function test_decimal_precision_for_line_and_order_totals(): void
    {
        $this->assertSame('0.30', Money::multiply('0.10', 3));
        $this->assertSame('19.99', Money::of('19.990'));
        $this->assertSame('39.98', Money::add('19.99', '19.99'));

        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '19.99');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'decimal-1',
        ]);

        $this->assertSame('19.99', $order->items->first()->unit_price);
        $this->assertSame('39.98', $order->items->first()->line_total);
        $this->assertSame('39.98', $order->subtotal);
        $this->assertSame('39.98', $order->total);
    }

    public function test_draft_creation_does_not_deduct_stock(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '100.00');

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'stock-open-draft',
        ]);

        $this->assertSame(5, $variant->fresh()->stock_quantity);

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'draft-no-stock',
        ]);

        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(1, Order::query()->count());
    }

    public function test_duplicate_idempotency_key_does_not_create_second_order(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '25.00');

        $first = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-order',
        ]);

        $second = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-order',
        ]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderItem::query()->count());
        $this->assertSame(0, StockMovement::query()->where('reference', 'like', 'order:%')->count());
    }

    public function test_orders_schema_includes_business_scope_and_sku_snapshot(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'business_id'));
        $this->assertTrue(Schema::hasColumn('orders', 'idempotency_key'));
        $this->assertTrue(Schema::hasColumn('orders', 'created_by_user_id'));
        $this->assertTrue(Schema::hasColumn('orders', 'customer_id'));
        $this->assertTrue(Schema::hasColumn('order_items', 'sku'));
    }

    public function test_guests_and_missing_business_context_are_rejected(): void
    {
        $this->get(route('orders.index'))->assertRedirect(route('sign-in'));

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('orders.index'))
            ->assertForbidden();
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(
        string $name,
        string $slug,
        string $price,
        string $variantSku = 'VAR-001',
        string $productName = 'Test Product',
    ): array {
        [$user, $business] = $this->memberWithBusiness($name, $slug);
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROD-'.$slug,
            'name' => $productName,
            'description' => null,
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $variantSku,
            'name' => 'Default',
            'price' => $price,
            'cost_price' => '1.00',
            'is_available' => true,
        ]);

        return [$user, $business, $variant];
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
        $this->attach($user, $business);

        return [$user, $business];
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
}
