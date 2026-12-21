<?php

namespace Tests\Feature\Customers;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Customers\Models\Customer;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerInsightTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_show_lists_confirmed_spend_and_blocks_cross_tenant(): void
    {
        $userA = User::factory()->create(['is_platform_admin' => false]);
        $businessA = app(BusinessService::class)->create(['name' => 'A', 'slug' => 'crm-a']);
        BusinessMembership::query()->create([
            'business_id' => $businessA->id,
            'user_id' => $userA->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        $userB = User::factory()->create(['is_platform_admin' => false]);
        $businessB = app(BusinessService::class)->create(['name' => 'B', 'slug' => 'crm-b']);
        BusinessMembership::query()->create([
            'business_id' => $businessB->id,
            'user_id' => $userB->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        $customer = Customer::query()->create([
            'business_id' => $businessA->id,
            'name' => 'Nimal CRM',
            'phone' => '0770000000',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'business_id' => $businessA->id,
            'sku' => 'CRM-P',
            'name' => 'CRM Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'CRM-V',
            'name' => 'Default',
            'price' => '500.00',
            'stock_quantity' => 0,
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($businessA, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'crm-open-1',
        ]);

        $order = app(OrderService::class)->createDraft($businessA, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 2]],
            'customer_id' => $customer->id,
            'delivery_fee_amount' => '0.00',
            'user' => $userA,
            'idempotency_key' => 'crm-order-1',
        ]);
        app(OrderService::class)->confirm($businessA, $order, $userA);

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('customers.show', $customer))
            ->assertOk()
            ->assertSee('Nimal CRM', false)
            ->assertSee('1000.00', false)
            ->assertSee('CRM Product', false);

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('customers.show', $customer))
            ->assertForbidden();
    }
}
