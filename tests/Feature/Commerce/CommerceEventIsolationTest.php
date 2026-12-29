<?php

namespace Tests\Feature\Commerce;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Models\CommerceSyncEvent;
use App\Domain\Commerce\Services\CommerceConnectionService;
use App\Domain\Commerce\Services\CommerceProductSyncService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 0A fix G: one failing commerce event must not leave partial writes,
 * disable the connection, or be permanently unrecoverable.
 */
class CommerceEventIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_event_rolls_back_partial_writes_and_keeps_connection_usable(): void
    {
        $business = $this->connectedBusiness();
        $sync = app(CommerceProductSyncService::class);

        ProductVariant::creating(function (): void {
            throw new RuntimeException('variant write failed');
        });

        $failed = $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-bad', 'product.create', $this->payload(2001, 'Broken Tee'));

        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('variant write failed', (string) $failed->last_error);
        $this->assertSame(0, Product::query()->where('external_commerce_key', 'shopify:2001')->count(), 'Partial product must be rolled back.');

        $connection = app(CommerceConnectionService::class)->find($business, CommerceProvider::Shopify);
        $this->assertSame('connected', $connection->status);
        $this->assertStringContainsString('variant write failed', (string) $connection->last_error);

        ProductVariant::flushEventListeners();

        $next = $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-good', 'product.create', $this->payload(2002, 'Good Tee'));
        $this->assertSame('processed', $next->status);
        $this->assertSame(1, Product::query()->where('external_commerce_key', 'shopify:2002')->count());
        $this->assertNull(app(CommerceConnectionService::class)->find($business, CommerceProvider::Shopify)->last_error);
    }

    public function test_redelivery_of_failed_event_is_reprocessed_once(): void
    {
        $business = $this->connectedBusiness();
        $sync = app(CommerceProductSyncService::class);

        ProductVariant::creating(function (): void {
            throw new RuntimeException('transient');
        });
        $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-retry', 'product.create', $this->payload(3001, 'Retry Tee'));
        ProductVariant::flushEventListeners();

        $retried = $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-retry', 'product.create', $this->payload(3001, 'Retry Tee'));
        $replay = $sync->acceptEvent($business, CommerceProvider::Shopify, 'evt-retry', 'product.create', $this->payload(3001, 'Retry Tee'));

        $this->assertSame('processed', $retried->status);
        $this->assertSame($retried->id, $replay->id);
        $this->assertSame(1, CommerceSyncEvent::query()->where('external_event_id', 'evt-retry')->count());
        $this->assertSame(1, Product::query()->where('external_commerce_key', 'shopify:3001')->count());
        $this->assertSame(1, ProductVariant::query()->whereHas('product', fn ($q) => $q->where('external_commerce_key', 'shopify:3001'))->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $id, string $title): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'status' => 'active',
            'variants' => [['sku' => 'SKU-'.$id, 'price' => '1500.00', 'available' => true]],
        ];
    }

    private function connectedBusiness(): Business
    {
        $business = app(BusinessService::class)->create(['name' => 'Isolation Shop', 'slug' => 'isolation-shop']);
        app(BusinessService::class)->addMembership($business, User::factory()->create(), 'member');
        app(CommerceConnectionService::class)->connect($business, CommerceProvider::Shopify, [
            'shop_domain' => 'isolation.myshopify.com',
            'access_token' => 'shpat_test_token',
        ]);

        return $business;
    }
}
