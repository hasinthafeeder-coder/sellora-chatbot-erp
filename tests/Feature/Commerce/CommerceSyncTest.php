<?php

namespace Tests\Feature\Commerce;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Services\CommerceConnectionService;
use App\Domain\Commerce\Services\CommerceProductSyncService;
use App\Domain\Products\Models\Product;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CommerceSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopify_connect_and_idempotent_product_event(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('integrations.commerce.connect'), [
                'provider' => 'shopify',
                'shop_domain' => 'demo.myshopify.com',
                'access_token' => 'shpat_test_token',
            ])
            ->assertRedirect(route('integrations.commerce.index'));

        $connection = app(CommerceConnectionService::class)->find($business, CommerceProvider::Shopify);
        $this->assertNotNull($connection);
        $this->assertSame('connected', $connection->status);
        $this->assertSame('shpat_test_token', $connection->credentials()['access_token'] ?? null);

        $sync = app(CommerceProductSyncService::class);
        $payload = [
            'id' => 1001,
            'title' => 'Synced Tee',
            'status' => 'active',
            'variants' => [
                ['sku' => 'TEE-1001', 'price' => '1990.00', 'available' => true],
            ],
        ];

        $first = $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-1', 'product.create', $payload);
        $second = $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-1', 'product.create', $payload);

        $this->assertSame($first->id, $second->id);
        $this->assertSame('processed', $first->status);

        $product = Product::query()
            ->where('business_id', $business->id)
            ->where('external_commerce_key', 'shopify:1001')
            ->first();
        $this->assertNotNull($product);
        $this->assertSame('Synced Tee', $product->name);
        $this->assertSame('1990.00', (string) $product->variants()->first()->price);
    }

    public function test_pull_reports_provider_failure_without_fabricating_success(): void
    {
        [$user, $business] = $this->memberWithBusiness('Woo Shop', 'woo-shop');

        app(CommerceConnectionService::class)->connect($business, CommerceProvider::WooCommerce, [
            'shop_domain' => 'example.com',
            'consumer_key' => 'ck_test',
            'consumer_secret' => 'cs_test',
        ]);

        Http::fake([
            'https://example.com/wp-json/wc/v3/products*' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $result = app(CommerceProductSyncService::class)->pullProducts($business, CommerceProvider::WooCommerce);
        $this->assertSame(0, $result['imported']);
        $this->assertNotNull($result['error']);
        $this->assertStringContainsString('WooCommerce product pull failed', $result['error']);
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business}
     */
    private function memberWithBusiness(string $name = 'Commerce Shop', string $slug = 'commerce-shop'): array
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
}
