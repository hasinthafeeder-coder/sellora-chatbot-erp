<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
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
use Tests\TestCase;

/**
 * Phase 4B — draft/proposed order idempotency replay integrity.
 *
 * Unique-constraint race recovery shares assertIdempotentReplayMatches with the
 * early-return path. Concurrent race verification is opt-in Postgres only
 * (see OrderIdempotencyPostgresTest); these SQLite tests do not claim concurrency.
 */
class OrderIdempotencyIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_same_key_and_equivalent_payload_returns_same_order(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        $payload = [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'customer_name' => 'Nimal',
            'customer_phone' => '0771111111',
            'delivery_address' => 'Colombo',
            'postal_code' => '00300',
            'payment_method' => 'COD',
            'user' => $user,
            'idempotency_key' => 'idem-eq-1',
        ];

        $first = app(OrderService::class)->createDraft($business, $payload);
        $second = app(OrderService::class)->createDraft($business, $payload);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, OrderItem::query()->count());
    }

    public function test_same_key_with_different_quantity_is_rejected(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-qty',
        ]);

        $this->expectException(OrderException::class);
        $this->expectExceptionMessage('Idempotency key was already used for a different order.');

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 3],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-qty',
        ]);
    }

    public function test_same_key_with_different_variant_is_rejected(): void
    {
        [$user, $business, $variantA] = $this->memberWithVariant(variantSku: 'VAR-A');
        $variantB = $this->addVariant($business, 'VAR-B', '80.00');

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-variant',
        ]);

        $this->expectException(OrderException::class);
        $this->expectExceptionMessage('Idempotency key was already used for a different order.');

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variantB->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-variant',
        ]);
    }

    public function test_same_key_cannot_cross_business_boundaries(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a-idem');
        [$userB, $businessB, $variantB] = $this->memberWithVariant('Shop B', 'shop-b-idem', '40.00', 'VAR-B');

        $orderA = app(OrderService::class)->createDraft($businessA, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $userA,
            'idempotency_key' => 'shared-business-key',
        ]);

        $orderB = app(OrderService::class)->createDraft($businessB, [
            'items' => [
                ['product_variant_id' => $variantB->id, 'quantity' => 1],
            ],
            'user' => $userB,
            'idempotency_key' => 'shared-business-key',
        ]);

        $this->assertNotSame($orderA->id, $orderB->id);
        $this->assertSame($businessA->id, $orderA->business_id);
        $this->assertSame($businessB->id, $orderB->business_id);
        $this->assertSame(2, Order::query()->count());
    }

    public function test_null_idempotency_key_creates_distinct_orders(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        $first = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => null,
        ]);

        $second = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            // omitted key — same as null / blank; not mandatory
        ]);

        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($first->idempotency_key);
        $this->assertNull($second->idempotency_key);
        $this->assertSame(2, Order::query()->count());
    }

    public function test_mismatched_customer_fields_are_rejected_on_replay(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'customer_name' => 'Nimal',
            'user' => $user,
            'idempotency_key' => 'idem-customer',
        ]);

        $this->expectException(OrderException::class);
        $this->expectExceptionMessage('Idempotency key was already used for a different order.');

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'customer_name' => 'Ayesha',
            'user' => $user,
            'idempotency_key' => 'idem-customer',
        ]);
    }

    public function test_proposed_replay_equivalent_payload_returns_same_order(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        $proposal = [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'idempotency_key' => 'idem-proposed-1',
        ];

        $first = app(OrderService::class)->createProposed($business, $proposal, ['user' => $user]);
        $second = app(OrderService::class)->createProposed($business, $proposal, ['user' => $user]);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(OrderStatus::Proposed, $first->status);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_order_creation_does_not_mutate_stock_on_replay_or_reject(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 7,
            'idempotency_key' => 'idem-stock-open',
        ]);

        $this->assertSame(7, $variant->fresh()->stock_quantity);

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-no-stock',
        ]);

        app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'idem-no-stock',
        ]);

        try {
            app(OrderService::class)->createDraft($business, [
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 9],
                ],
                'user' => $user,
                'idempotency_key' => 'idem-no-stock',
            ]);
            $this->fail('Expected mismatched replay to throw.');
        } catch (OrderException) {
            // expected
        }

        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(1, Order::query()->count());
    }

    public function test_line_snapshots_and_tenant_isolation_still_hold_with_idempotency(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'snap-a', '55.00', 'SNAP-A');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'snap-b');

        $order = app(OrderService::class)->createDraft($businessA, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $userA,
            'idempotency_key' => 'idem-snap',
        ]);

        $variantA->update(['price' => '999.00', 'sku' => 'SNAP-A-NEW']);

        $replay = app(OrderService::class)->createDraft($businessA, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $userA,
            'idempotency_key' => 'idem-snap',
        ]);

        $this->assertSame($order->id, $replay->id);
        $this->assertSame('55.00', $replay->items->first()->unit_price);
        $this->assertSame('SNAP-A', $replay->items->first()->sku);
        $this->assertSame(0, Order::query()->where('business_id', $businessB->id)->count());
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(
        string $name = 'Shop A',
        string $slug = 'shop-a-idempotency',
        string $price = '25.00',
        string $variantSku = 'VAR-001',
    ): array {
        [$user, $business] = $this->memberWithBusiness($name, $slug);
        $variant = $this->addVariant($business, $variantSku, $price);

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

    private function addVariant(Business $business, string $sku, string $price): ProductVariant
    {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROD-'.$sku,
            'name' => 'Product '.$sku,
            'description' => null,
            'is_active' => true,
        ]);

        return ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku,
            'name' => 'Default',
            'price' => $price,
            'cost_price' => '1.00',
            'is_available' => true,
        ]);
    }

    private function attach(User $user, Business $business): BusinessMembership
    {
        return app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
    }
}
