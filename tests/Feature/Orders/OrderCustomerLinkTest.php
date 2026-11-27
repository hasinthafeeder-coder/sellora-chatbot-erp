<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Task 28 — Optional customer association on draft orders.
 */
class OrderCustomerLinkTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_create_draft_order_with_eligible_customer(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '100.00');
        $customer = $this->createCustomer($business, 'Nimal Perera', '0771234567');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.create'))
            ->assertOk()
            ->assertSee('Nimal Perera', false)
            ->assertSee('No customer', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('orders.store'), [
                'customer_id' => $customer->id,
                'customer_name' => 'Should Be Ignored',
                'customer_phone' => '0000000000',
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 2],
                ],
                'idempotency_key' => 'order-customer-1',
            ])
            ->assertRedirect();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame($business->id, $order->business_id);
        $this->assertSame($customer->id, $order->customer_id);
        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertSame('Nimal Perera', $order->customer_name);
        $this->assertSame('0771234567', $order->customer_phone);
        $this->assertSame('200.00', $order->total);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Nimal Perera', false)
            ->assertSee('Customer #'.$customer->id, false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Nimal Perera', false)
            ->assertSee('0771234567', false)
            ->assertSee('Linked customer record', false)
            ->assertSee('200.00', false);
    }

    public function test_draft_order_without_customer_remains_allowed(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '50.00');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'customer_name' => 'Walk-in Guest',
            'customer_phone' => '0710000000',
            'user' => $user,
            'idempotency_key' => 'no-customer-1',
        ]);

        $this->assertNull($order->customer_id);
        $this->assertSame('Walk-in Guest', $order->customer_name);
        $this->assertSame('0710000000', $order->customer_phone);
        $this->assertSame('50.00', $order->total);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Walk-in Guest', false)
            ->assertDontSee('Linked customer record', false);
    }

    public function test_rejects_cross_business_and_inactive_customers(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreignCustomer = $this->createCustomer($businessB, 'Foreign Customer', '0755555555');
        $inactive = $this->createCustomer($businessA, 'Inactive Local', '0766666666');
        $inactive->update(['is_active' => false]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('orders.create'))
            ->post(route('orders.store'), [
                'customer_id' => $foreignCustomer->id,
                'items' => [
                    ['product_variant_id' => $variantA->id, 'quantity' => 1],
                ],
                'idempotency_key' => 'cross-customer',
            ])
            ->assertRedirect(route('orders.create'))
            ->assertSessionHasErrors('customer_id');

        $this->assertSame(0, Order::query()->count());

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('orders.create'))
            ->post(route('orders.store'), [
                'customer_id' => $inactive->id,
                'items' => [
                    ['product_variant_id' => $variantA->id, 'quantity' => 1],
                ],
                'idempotency_key' => 'inactive-customer',
            ])
            ->assertRedirect(route('orders.create'))
            ->assertSessionHasErrors('customer_id');

        $this->assertSame(0, Order::query()->count());

        $this->expectException(OrderException::class);
        $this->expectExceptionMessage('Customer does not belong to this business.');

        app(OrderService::class)->createDraft($businessA, [
            'customer_id' => $foreignCustomer->id,
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $userA,
        ]);
    }

    public function test_customer_snapshots_survive_rename_and_deactivate(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '25.50');
        $customer = $this->createCustomer($business, 'Original Name', '0771111111');

        $order = app(OrderService::class)->createDraft($business, [
            'customer_id' => $customer->id,
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'snap-customer',
        ]);

        $this->assertSame('51.00', $order->total);
        $this->assertSame('Original Name', $order->customer_name);
        $this->assertSame('0771111111', $order->customer_phone);

        $customer->update([
            'name' => 'Renamed Customer',
            'phone' => '0779999999',
            'is_active' => false,
        ]);

        $order->refresh()->load('customer');

        $this->assertSame($customer->id, $order->customer_id);
        $this->assertSame('Original Name', $order->customer_name);
        $this->assertSame('0771111111', $order->customer_phone);
        $this->assertSame('51.00', $order->total);
        $this->assertFalse($order->customer->is_active);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Original Name', false)
            ->assertSee('0771111111', false)
            ->assertDontSee('Renamed Customer', false)
            ->assertSee('(inactive)', false);
    }

    public function test_forged_business_id_does_not_attach_foreign_customer(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a', '15.00');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreignCustomer = $this->createCustomer($businessB, 'Other Biz Customer');

        // Body business_id is a BusinessContext selection hint; non-member forge → 403.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('orders.store'), [
                'business_id' => $businessB->id,
                'customer_id' => $foreignCustomer->id,
                'items' => [
                    ['product_variant_id' => $variantA->id, 'quantity' => 1],
                ],
                'idempotency_key' => 'forged-biz',
            ])
            ->assertForbidden();

        $this->assertSame(0, Order::query()->count());

        // Dual membership: prohibited ownership field must still block create.
        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('orders.create'))
            ->post(route('orders.store'), [
                'business_id' => $businessB->id,
                'customer_id' => $foreignCustomer->id,
                'items' => [
                    ['product_variant_id' => $variantA->id, 'quantity' => 1],
                ],
                'idempotency_key' => 'forged-biz-dual',
            ])
            ->assertRedirect(route('orders.create'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    public function test_orders_schema_includes_customer_id(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'customer_id'));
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

    private function createCustomer(Business $business, string $name, ?string $phone = null): Customer
    {
        return Customer::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => true,
        ]);
    }
}
