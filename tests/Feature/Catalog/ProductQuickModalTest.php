<?php

namespace Tests\Feature\Catalog;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Services\BusinessKnowledgeGateService;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductQuickModalTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_product_index_exposes_create_and_edit_modals_with_full_page_fallbacks(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-modal');
        $product = $this->createProduct($business, 'MODAL-EDIT-1', 'Modal edit target');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('id="product-create-title"', false)
            ->assertSee('name="ui_context"', false)
            ->assertSee('value="modal"', false)
            ->assertSee('x-on:click.prevent="show()"', false)
            ->assertSee('href="'.route('products.create').'"', false)
            ->assertSee('id="product-edit-'.$product->id.'-title"', false)
            ->assertSee('href="'.route('products.edit', $product).'"', false)
            ->assertSee('name="ui_product_id"', false)
            ->assertSee('value="'.$product->id.'"', false)
            ->assertSee('dataset.submitting', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('products.create'))
            ->assertOk()
            ->assertSee('action="'.route('products.store').'"', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('products.edit', $product))
            ->assertOk()
            ->assertSee('action="'.route('products.update', $product).'"', false);
    }

    public function test_modal_create_uses_catalog_rules_and_returns_to_product_index(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-create');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.index'))
            ->post(route('products.store'), [
                'name' => 'Modal Created Product',
                'sku' => 'MODAL-CREATE-1',
                'description' => 'Created in the quick form',
                'is_active' => '1',
                'variant_name' => 'Standard',
                'variant_sku' => 'MODAL-CREATE-1-V1',
                'selling_price' => '1250.00',
                'cost_price' => '800.00',
                'ui_context' => 'modal',
            ])
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Product created.');

        $product = Product::query()->where('sku', 'MODAL-CREATE-1')->firstOrFail();
        $variant = $product->variants()->firstOrFail();
        $this->assertSame($business->id, $product->business_id);
        $this->assertSame('1250.00', $variant->price);
        $this->assertSame('800.00', $variant->cost_price);

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('Product created.', false)
            ->assertSee('Modal Created Product', false);
    }

    public function test_modal_edit_updates_existing_product_and_variant_without_changing_stock_or_variant_membership(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-edit');
        $product = $this->createPricedProduct($business, 'MODAL-UPDATE-1');
        $variant = $product->variants->firstOrFail();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.index'))
            ->put(route('products.update', $product), [
                'name' => 'Modal Updated Product',
                'sku' => $product->sku,
                'description' => 'Updated in the quick form',
                'is_active' => '1',
                'variants' => [
                    [
                        'id' => $variant->id,
                        'name' => 'Updated standard',
                        'sku' => $variant->sku,
                        'price' => '1500.00',
                        'cost_price' => '900.00',
                        'is_available' => '1',
                    ],
                ],
                'ui_context' => 'modal',
                'ui_product_id' => $product->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Product updated.');

        $product->refresh();
        $variant->refresh();
        $this->assertSame('Modal Updated Product', $product->name);
        $this->assertSame(1, $product->variants()->count());
        $this->assertSame('Updated standard', $variant->name);
        $this->assertSame('1500.00', $variant->price);
        $this->assertSame(0, $variant->stock_quantity);
    }

    public function test_modal_validation_errors_reopen_create_with_field_errors_and_old_input(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-create-errors');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.index'))
            ->followingRedirects()
            ->post(route('products.store'), [
                'name' => '',
                'sku' => 'MODAL-OLD-SKU',
                'description' => 'Keep this description',
                'is_active' => '1',
                'ui_context' => 'modal',
            ])
            ->assertOk()
            ->assertSee('Could not save product', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="product-create-name-error"', false)
            ->assertSee('value="MODAL-OLD-SKU"', false)
            ->assertSee('Keep this description', false);

        $this->assertSame(0, Product::query()->count());
    }

    public function test_modal_edit_validation_errors_reopen_matching_product_and_preserve_variant_input(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-edit-errors');
        $product = $this->createPricedProduct($business, 'MODAL-EDIT-ERROR-1');
        $variant = $product->variants->firstOrFail();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.index'))
            ->followingRedirects()
            ->put(route('products.update', $product), [
                'name' => 'Attempted modal edit',
                'sku' => $product->sku,
                'is_active' => '1',
                'variants' => [
                    [
                        'id' => $variant->id,
                        'name' => 'Entered variant name',
                        'sku' => $variant->sku,
                        'price' => '-1',
                        'cost_price' => '',
                        'is_available' => '1',
                    ],
                ],
                'ui_context' => 'modal',
                'ui_product_id' => $product->id,
            ])
            ->assertOk()
            ->assertSee('id="product-edit-'.$product->id.'-title"', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="product-edit-'.$product->id.'-variant-0-price-error"', false)
            ->assertSee('value="Entered variant name"', false);

        $this->assertSame('Modal priced product '.$product->sku, $product->fresh()->name);
        $this->assertSame('100.00', $variant->fresh()->price);
    }

    public function test_modal_rejects_duplicate_product_and_variant_skus(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-skus');
        $this->createPricedProduct($business, 'MODAL-DUPLICATE-1');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.index'))
            ->post(route('products.store'), [
                'name' => 'Duplicate SKU Product',
                'sku' => 'MODAL-DUPLICATE-1',
                'variant_name' => 'Duplicate variant',
                'variant_sku' => 'MODAL-DUPLICATE-1-V1',
                'selling_price' => '200.00',
                'ui_context' => 'modal',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['sku', 'variant_sku']);

        $this->assertSame(1, Product::query()->where('sku', 'MODAL-DUPLICATE-1')->count());
    }

    public function test_modal_cannot_update_another_business_product(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-product-boundary');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-product-boundary');
        $foreignProduct = $this->createProduct($businessB, 'FOREIGN-MODAL-1', 'Foreign product');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('products.index'))
            ->put(route('products.update', $foreignProduct), [
                'name' => 'Cross-tenant edit',
                'sku' => $foreignProduct->sku,
                'is_active' => '1',
                'ui_context' => 'modal',
                'ui_product_id' => $foreignProduct->id,
            ])
            ->assertForbidden();

        $this->assertSame('Foreign product', $foreignProduct->fresh()->name);
        $this->assertSame($businessB->id, $foreignProduct->fresh()->business_id);
    }

    public function test_modal_create_rejects_forged_business_id(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-product-forge');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-product-forge');
        app(BusinessService::class)->addMembership($businessB, $userA, self::TEST_ROLE);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('products.index'))
            ->post(route('products.store'), [
                'name' => 'Forged tenant product',
                'sku' => 'FORGED-MODAL-1',
                'is_active' => '1',
                'ui_context' => 'modal',
                'business_id' => $businessB->id,
            ])
            ->assertRedirect(route('products.index'))
            ->assertSessionHasErrors('business_id');

        $this->assertDatabaseMissing('products', ['sku' => 'FORGED-MODAL-1']);
        $this->assertDatabaseMissing('products', [
            'business_id' => $businessB->id,
            'sku' => 'FORGED-MODAL-1',
        ]);
    }

    public function test_modal_catalog_change_makes_knowledge_approval_stale(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-stale');
        app(BusinessKnowledgeService::class)->upsert($business, $this->completeKnowledgePayload());
        $product = $this->createPricedProduct($business, 'MODAL-STALE-1');
        $variant = $product->variants->firstOrFail();
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        $this->assertNotNull(
            BusinessKnowledge::query()->where('business_id', $business->id)->value('knowledge_approved_fingerprint')
        );

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.index'))
            ->put(route('products.update', $product), [
                'name' => $product->name,
                'sku' => $product->sku,
                'is_active' => '1',
                'variants' => [
                    [
                        'id' => $variant->id,
                        'name' => $variant->name,
                        'sku' => $variant->sku,
                        'price' => '175.00',
                        'cost_price' => '50.00',
                        'is_available' => '1',
                    ],
                ],
                'ui_context' => 'modal',
                'ui_product_id' => $product->id,
            ])
            ->assertRedirect(route('products.index'))
            ->assertSessionHas('success', 'Product updated.');

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business->fresh());
        $this->assertSame(BusinessKnowledgeGateService::STATUS_STALE, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
    }

    public function test_product_search_and_pagination_remain_compatible_with_modal_list(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-product-list');
        for ($index = 1; $index <= 16; $index++) {
            $this->createProduct(
                $business,
                'LIST-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'Catalog Product '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            );
        }
        $this->createProduct($business, 'OTHER-LIST-1', 'Unmatched Product');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('products.index', ['q' => 'Catalog Product', 'page' => 2]))
            ->assertOk()
            ->assertSee('value="Catalog Product"', false)
            ->assertSee('Catalog Product 16', false)
            ->assertDontSee('Unmatched Product', false)
            ->assertSee('aria-current="page"', false);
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

    private function createProduct(Business $business, string $sku, string $name): Product
    {
        return Product::query()->create([
            'business_id' => $business->id,
            'sku' => $sku,
            'name' => $name,
            'description' => 'Product description',
            'is_active' => true,
        ]);
    }

    private function createPricedProduct(Business $business, string $sku): Product
    {
        $product = $this->createProduct($business, $sku, 'Modal priced product '.$sku);
        ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku.'-V1',
            'name' => 'Standard',
            'price' => '100.00',
            'cost_price' => '50.00',
            'is_available' => true,
        ]);

        return $product->fresh(['category', 'variants']);
    }

    /**
     * @return array<string, mixed>
     */
    private function completeKnowledgePayload(): array
    {
        return [
            'description' => 'We sell linen fashion across Colombo.',
            'opening_hours' => 'Mon-Sat 10:00-18:00',
            'delivery_areas' => 'Colombo and suburbs',
            'delivery_fees_rules' => 'Flat fee inside Colombo',
            'delivery_fee_amount' => '350.00',
            'cod_available' => '1',
            'return_exchange_policy' => '7-day exchange for unused items',
            'assistant_instructions' => 'Reply clearly and escalate disputes to a human.',
            'faqs' => [
                ['question' => 'Do you deliver to Kandy?', 'answer' => 'Not yet.'],
            ],
        ];
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
