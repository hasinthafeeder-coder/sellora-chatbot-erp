<?php

namespace Tests\Feature\Commerce;

use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Services\CommerceConnectionService;
use App\Domain\Commerce\Models\CommerceSyncEvent;
use App\Domain\Products\Models\Product;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommerceWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopify_webhook_requires_valid_hmac_and_is_idempotent(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $connection = app(CommerceConnectionService::class)->connect($business, CommerceProvider::Shopify, [
            'shop_domain' => 'demo.myshopify.com',
            'access_token' => 'shpat_test',
        ]);

        $payload = json_encode([
            'id' => 55,
            'title' => 'Webhook Tee',
            'status' => 'active',
            'variants' => [['sku' => 'WH-55', 'price' => '10.00', 'available' => true]],
        ], JSON_THROW_ON_ERROR);

        $hmac = base64_encode(hash_hmac('sha256', $payload, (string) $connection->webhook_secret, true));

        $this->call(
            'POST',
            route('integrations.commerce.shopify.webhook', ['token' => $connection->webhook_endpoint_token]),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac,
                'HTTP_X_SHOPIFY_TOPIC' => 'products/create',
                'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'wh-55',
            ],
            $payload,
        )->assertOk();

        $this->assertSame(1, Product::query()->where('business_id', $business->id)->count());
        $this->assertSame(1, CommerceSyncEvent::query()->where('business_id', $business->id)->count());

        // Retry with same webhook id must not duplicate.
        $this->call(
            'POST',
            route('integrations.commerce.shopify.webhook', ['token' => $connection->webhook_endpoint_token]),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_SHOPIFY_HMAC_SHA256' => $hmac,
                'HTTP_X_SHOPIFY_TOPIC' => 'products/create',
                'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'wh-55',
            ],
            $payload,
        )->assertOk();

        $this->assertSame(1, CommerceSyncEvent::query()->where('business_id', $business->id)->count());

        $this->call(
            'POST',
            route('integrations.commerce.shopify.webhook', ['token' => $connection->webhook_endpoint_token]),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_SHOPIFY_HMAC_SHA256' => 'bad',
                'HTTP_X_SHOPIFY_TOPIC' => 'products/create',
                'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'wh-56',
            ],
            $payload,
        )->assertUnauthorized();
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business}
     */
    private function memberWithBusiness(): array
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => 'Webhook Shop',
            'slug' => 'webhook-shop',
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
