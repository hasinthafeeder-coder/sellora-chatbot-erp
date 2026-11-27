<?php

namespace Tests\Feature\Catalog;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductCatalogService;
use App\Domain\Products\Services\ProductKnowledgeService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class CatalogTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_list_and_create_products(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('Products', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.store'), [
                'name' => 'Linen Shirt',
                'sku' => 'SHIRT-001',
                'description' => 'A shirt',
                'is_active' => '1',
                'selling_price' => '1990.50',
                'cost_price' => '900.25',
                'variant_name' => 'Default',
                'variant_sku' => 'SHIRT-001-V1',
            ])
            ->assertRedirect();

        $product = Product::query()->where('sku', 'SHIRT-001')->first();
        $this->assertNotNull($product);
        $this->assertSame($business->id, $product->business_id);
        $this->assertSame('1990.50', $product->variants()->first()->price);
        $this->assertSame('900.25', $product->variants()->first()->cost_price);
    }

    public function test_authorized_member_can_edit_and_deactivate_own_products(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $product = $this->createProduct($business, 'EDIT-001', 'Editable');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('products.update', $product), [
                'name' => 'Editable Updated',
                'sku' => 'EDIT-001',
                'description' => 'Updated',
                'is_active' => '1',
            ])
            ->assertRedirect(route('products.edit', $product));

        $this->assertSame('Editable Updated', $product->fresh()->name);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.deactivate', $product))
            ->assertRedirect(route('products.index'));

        $this->assertFalse($product->fresh()->is_active);
    }

    public function test_authorized_member_can_manage_own_categories(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('categories.store'), [
                'name' => 'Dresses',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $category = Category::query()->where('name', 'Dresses')->first();
        $this->assertNotNull($category);
        $this->assertSame($business->id, $category->business_id);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('categories.update', $category), [
                'name' => 'Summer Dresses',
                'is_active' => '1',
            ])
            ->assertRedirect(route('categories.edit', $category));

        $this->assertSame('Summer Dresses', $category->fresh()->name);
    }

    public function test_product_cannot_reference_another_business_category(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $foreignCategory = Category::query()->create([
            'business_id' => $businessB->id,
            'name' => 'Foreign',
            'is_active' => true,
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('products.store'), [
                'name' => 'Cross Category',
                'sku' => 'CROSS-001',
                'category_id' => $foreignCategory->id,
                'is_active' => '1',
            ])
            ->assertSessionHasErrors('category_id');

        $this->assertDatabaseMissing('products', [
            'business_id' => $businessA->id,
            'sku' => 'CROSS-001',
        ]);
    }

    public function test_user_cannot_read_or_modify_another_business_product_by_id(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreignProduct = $this->createProduct($businessB, 'B-ONLY', 'Business B Product');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('products.edit', $foreignProduct))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('products.update', $foreignProduct), [
                'name' => 'Hijacked',
                'sku' => 'B-ONLY',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('products.deactivate', $foreignProduct))
            ->assertForbidden();

        $this->assertSame('Business B Product', $foreignProduct->fresh()->name);
        $this->assertTrue($foreignProduct->fresh()->is_active);
    }

    public function test_user_cannot_read_or_modify_another_business_category_by_id(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $foreignCategory = Category::query()->create([
            'business_id' => $businessB->id,
            'name' => 'Secret',
            'is_active' => true,
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('categories.edit', $foreignCategory))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('categories.update', $foreignCategory), [
                'name' => 'Stolen',
                'is_active' => '1',
            ])
            ->assertForbidden();

        $this->assertSame('Secret', $foreignCategory->fresh()->name);
    }

    public function test_duplicate_product_sku_rejected_within_one_business(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->createProduct($business, 'DUP-001', 'First');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.store'), [
                'name' => 'Second',
                'sku' => 'DUP-001',
                'is_active' => '1',
            ])
            ->assertSessionHasErrors('sku');
    }

    public function test_different_businesses_can_reuse_same_product_sku(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('products.store'), [
                'name' => 'Shared SKU A',
                'sku' => 'SHARED-SKU',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('products.store'), [
                'name' => 'Shared SKU B',
                'sku' => 'SHARED-SKU',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $this->assertSame(2, Product::query()->where('sku', 'SHARED-SKU')->count());
    }

    public function test_database_enforces_business_scoped_product_sku_uniqueness(): void
    {
        $business = $this->makeBusiness('Constraint Shop', 'constraint-shop');
        $this->createProduct($business, 'DB-DUP', 'One');

        $this->expectException(QueryException::class);

        Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'DB-DUP',
            'name' => 'Two',
            'is_active' => true,
        ]);
    }

    public function test_selling_price_and_cost_price_remain_distinct_with_decimal_precision(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.store'), [
                'name' => 'Priced Item',
                'sku' => 'PRICE-001',
                'is_active' => '1',
                'variant_name' => 'Standard',
                'variant_sku' => 'PRICE-001-V1',
                'selling_price' => '3490.00',
                'cost_price' => '2100.50',
            ])
            ->assertRedirect();

        $variant = ProductVariant::query()->where('sku', 'PRICE-001-V1')->first();
        $this->assertNotNull($variant);
        $this->assertSame('3490.00', $variant->price);
        $this->assertSame('2100.50', $variant->cost_price);
        $this->assertNotSame($variant->price, $variant->cost_price);

        $this->assertTrue(Schema::hasColumn('product_variants', 'cost_price'));
        $this->assertTrue(Schema::hasColumn('product_variants', 'price'));
    }

    public function test_catalog_money_uses_fixed_precision_half_up_not_binary_floats(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $catalog = app(ProductCatalogService::class);

        // Binary float round((float)"1.005", 2) often yields 1.00; BigDecimal HalfUp yields 1.01.
        $product = $catalog->create($business, [
            'name' => 'Half Cent',
            'sku' => 'HALF-001',
            'is_active' => true,
            'variant_name' => 'Default',
            'variant_sku' => 'HALF-001-V1',
            'selling_price' => '1.005',
            'cost_price' => '0.015',
        ]);

        $variant = $product->variants->first();
        $this->assertNotNull($variant);
        $this->assertSame('1.01', $variant->price);
        $this->assertSame('0.02', $variant->cost_price);

        $trailing = $catalog->create($business, [
            'name' => 'Trailing Zero',
            'sku' => 'HALF-002',
            'is_active' => true,
            'variant_name' => 'Default',
            'variant_sku' => 'HALF-002-V1',
            'selling_price' => '19.990',
            'cost_price' => '10.000',
        ]);

        $this->assertSame('19.99', $trailing->variants->first()->price);
        $this->assertSame('10.00', $trailing->variants->first()->cost_price);

        $updated = $catalog->update($product, [
            'variants' => [
                [
                    'id' => $variant->id,
                    'price' => '2.005',
                    'cost_price' => '1.995',
                ],
            ],
        ]);

        $this->assertSame('2.01', $updated->variants->first()->price);
        $this->assertSame('2.00', $updated->variants->first()->cost_price);
    }

    public function test_catalog_money_rejects_negative_and_invalid_amounts(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $catalog = app(ProductCatalogService::class);

        try {
            $catalog->create($business, [
                'name' => 'Bad Price',
                'sku' => 'BAD-001',
                'is_active' => true,
                'selling_price' => '-1.00',
                'variant_name' => 'Default',
                'variant_sku' => 'BAD-001-V1',
            ]);
            $this->fail('Expected negative selling price to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Selling price', $e->getMessage());
        }

        try {
            $catalog->create($business, [
                'name' => 'Bad Cost',
                'sku' => 'BAD-002',
                'is_active' => true,
                'selling_price' => '10.00',
                'cost_price' => 'not-a-number',
                'variant_name' => 'Default',
                'variant_sku' => 'BAD-002-V1',
            ]);
            $this->fail('Expected invalid cost price to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Cost price', $e->getMessage());
        }

        $this->assertSame(0, Product::query()->whereIn('sku', ['BAD-001', 'BAD-002'])->count());
    }

    public function test_cost_price_is_not_exposed_to_ai_product_knowledge(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $product = $this->createProduct($business, 'AI-001', 'AI Product');
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'AI-001-V1',
            'name' => 'Default',
            'price' => '100.00',
            'cost_price' => '40.00',
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 3,
            'reason' => 'Test stock',
            'idempotency_key' => 'catalog-ai-stock:AI-001-V1',
        ]);

        app(BusinessContext::class)->resolve($user, $business->id);
        $catalog = app(ProductKnowledgeService::class)->authoritativeCatalog();
        $prompt = app(ProductKnowledgeService::class)->toPromptContext();

        $variantPayload = $catalog['products'][0]['variants'][0];
        $this->assertArrayNotHasKey('cost_price', $variantPayload);
        $this->assertSame('100.00', $variantPayload['price']);
        $this->assertStringNotContainsString('40.00', $prompt);
        $this->assertStringNotContainsString('cost_price', $prompt);
    }

    public function test_guests_and_missing_business_context_are_rejected(): void
    {
        $this->get(route('products.index'))->assertRedirect(route('sign-in'));
        $this->get(route('categories.index'))->assertRedirect(route('sign-in'));

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('products.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->get(route('categories.index'))
            ->assertForbidden();
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness($name, $slug);
        $this->attach($user, $business);

        return [$user, $business];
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

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }

    private function createProduct(Business $business, string $sku, string $name): Product
    {
        return Product::query()->create([
            'business_id' => $business->id,
            'sku' => $sku,
            'name' => $name,
            'description' => $name.' description',
            'is_active' => true,
        ]);
    }
}
