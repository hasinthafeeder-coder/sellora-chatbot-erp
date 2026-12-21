<?php

namespace Tests\Feature\Reports;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_can_view_reports_and_export_csv(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();
        $this->seedStock($business, $variant, 10, 'report-open-1');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => 'Report Customer',
            'delivery_fee_amount' => '0.00',
            'user' => $user,
            'idempotency_key' => 'report-1',
        ]);

        app(OrderService::class)->confirm($business, $order, $user);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('reports'))
            ->assertOk()
            ->assertSee('Reports', false)
            ->assertSee('Confirmed sales', false)
            ->assertSee('Profit unavailable', false);

        $csv = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('reports.sales-csv'))
            ->assertOk();

        $csv->assertHeader('content-disposition');
        $this->assertStringContainsString('Report Customer', $csv->streamedContent());
    }

    public function test_reports_are_tenant_isolated(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('A', 'shop-a');
        $this->seedStock($businessA, $variantA, 10, 'report-open-iso');
        [$userB, $businessB] = $this->memberWithBusiness('B', 'shop-b');

        $order = app(OrderService::class)->createDraft($businessA, [
            'items' => [['product_variant_id' => $variantA->id, 'quantity' => 1]],
            'customer_name' => 'Secret Tenant A',
            'delivery_fee_amount' => '0.00',
            'user' => $userA,
            'idempotency_key' => 'iso-report',
        ]);
        app(OrderService::class)->confirm($businessA, $order, $userA);

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('reports'))
            ->assertOk()
            ->assertDontSee('Secret Tenant A', false);

        $csv = $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('reports.sales-csv'))
            ->assertOk();

        $this->assertStringNotContainsString('Secret Tenant A', $csv->streamedContent());
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business, 2: ProductVariant}
     */
    private function memberWithVariant(string $name = 'Shop', string $slug = 'shop'): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => strtoupper($slug).'-P',
            'name' => 'Report Product',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => strtoupper($slug).'-V',
            'name' => 'Default',
            'price' => '100.00',
            'stock_quantity' => 10,
            'is_available' => true,
        ]);

        return [$user, $business, $variant];
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        return [$user, $business];
    }

    private function seedStock($business, ProductVariant $variant, int $qty, string $key): void
    {
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => $qty,
            'idempotency_key' => $key,
        ]);
    }
}
