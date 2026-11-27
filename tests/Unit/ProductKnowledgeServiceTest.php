<?php

namespace Tests\Unit;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Products\Services\ProductKnowledgeService;
use App\Models\User;
use Database\Seeders\TestProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductKnowledgeServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_retrieves_seeded_test_product_and_variants(): void
    {
        $this->establishCatalogContext();

        $service = $this->app->make(ProductKnowledgeService::class);
        $catalog = $service->authoritativeCatalog();

        $this->assertSame(
            'TEST DATA — fictional catalog for AI Sales Proof v0.1',
            $catalog['data_classification']
        );
        $this->assertSame('LKR', $catalog['currency']);
        $this->assertCount(1, $catalog['products']);
        $this->assertSame("Women's Linen Dress", $catalog['products'][0]['name']);
        $this->assertCount(12, $catalog['products'][0]['variants']);

        $blackXl = collect($catalog['products'][0]['variants'])
            ->first(fn (array $variant) => $variant['sku'] === 'TEST-WLD-BLA-XL');

        $this->assertNotNull($blackXl);
        $this->assertSame(0, $blackXl['stock_quantity']);
        $this->assertFalse($blackXl['is_available']);
        $this->assertSame('3490.00', $blackXl['price']);
    }

    public function test_prompt_context_includes_authority_limitations(): void
    {
        $this->establishCatalogContext();

        $context = $this->app->make(ProductKnowledgeService::class)->toPromptContext();

        $this->assertStringContainsString('Authoritative product knowledge', $context);
        $this->assertStringContainsString("Women's Linen Dress", $context);
        $this->assertStringContainsString('Delivery fees are not configured', $context);
        $this->assertStringContainsString('TEST-WLD-BLA-XL', $context);
        $this->assertStringContainsString('stock=0', $context);
    }

    private function establishCatalogContext(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Catalog Shop',
            'slug' => 'catalog-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
        app(BusinessContext::class)->resolve($user, $business->id);

        (new TestProductSeeder)->run($business);
    }
}
