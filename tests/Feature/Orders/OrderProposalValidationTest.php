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
use App\Domain\Orders\Services\OrderExtractionService;
use App\Domain\Orders\Services\OrderProposalValidator;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 29 — Order proposal validation against catalog + draft/proposed boundary.
 */
class OrderProposalValidationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_valid_proposal_uses_catalog_prices_and_may_persist_as_proposed(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '1990.50');

        $payload = app(OrderExtractionService::class)->fromStructuredPayload([
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'customer_name' => 'Nimal',
            'idempotency_key' => 'proposal-valid-1',
            'intent' => 'place_order',
            'hallucinated_field' => 'drop-me',
        ]);

        $this->assertArrayNotHasKey('intent', $payload);
        $this->assertArrayNotHasKey('hallucinated_field', $payload);

        $result = app(OrderProposalValidator::class)->validate($business, $payload);

        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->errors());
        $this->assertSame('3981.00', $result->total());
        $this->assertSame('1990.50', $result->items()[0]['unit_price']);
        $this->assertSame($business->currency, $result->currency());

        $order = app(OrderService::class)->createProposed($business, $payload, ['user' => $user]);

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('3981.00', $order->total);
        $this->assertSame('Nimal', $order->customer_name);
        $this->assertNotNull($order->proposal_payload);
        $this->assertNull($order->validation_errors);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_validated_proposed_order_is_never_a_confirmed_sale_and_does_not_deduct_stock(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '100.00');

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'stock-open-proposed',
        ]);

        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'idempotency_key' => 'proposal-no-stock',
        ], ['user' => $user]);

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertNotSame('confirmed', $order->status->value);
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_invalid_proposal_does_not_persist_an_order(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->expectException(OrderException::class);

        try {
            app(OrderService::class)->createProposed($business, [
                'items' => [
                    ['product_variant_id' => 999999, 'quantity' => 1],
                ],
                'idempotency_key' => 'missing-variant',
            ], ['user' => $user]);
        } finally {
            $this->assertSame(0, Order::query()->count());
            $this->assertSame(0, OrderItem::query()->count());
        }
    }

    public function test_cross_business_variant_is_rejected(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, , $foreignVariant] = $this->memberWithVariant('Shop B', 'shop-b', '50.00');

        $result = app(OrderProposalValidator::class)->validate($businessA, [
            'items' => [
                ['product_variant_id' => $foreignVariant->id, 'quantity' => 1],
            ],
        ]);

        $this->assertFalse($result->isValid());
        $this->assertContains('Variant does not belong to this business.', $result->errors());
        $this->assertSame(0, Order::query()->count());
    }

    public function test_inactive_and_unavailable_variants_are_rejected_without_substitution(): void
    {
        [, $business, $activeVariant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00', 'ACTIVE');
        $inactiveProduct = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'INACTIVE-PROD',
            'name' => 'Inactive',
            'description' => null,
            'is_active' => false,
        ]);
        $inactiveVariant = ProductVariant::query()->create([
            'product_id' => $inactiveProduct->id,
            'sku' => 'INACTIVE-VAR',
            'name' => 'Default',
            'price' => '10.00',
            'cost_price' => '1.00',
            'is_available' => true,
        ]);

        $unavailableProduct = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'UNAVAIL-PROD',
            'name' => 'Unavailable',
            'description' => null,
            'is_active' => true,
        ]);
        $unavailableVariant = ProductVariant::query()->create([
            'product_id' => $unavailableProduct->id,
            'sku' => 'UNAVAIL-VAR',
            'name' => 'Default',
            'price' => '10.00',
            'cost_price' => '1.00',
            'is_available' => false,
        ]);

        $inactiveResult = app(OrderProposalValidator::class)->validate($business, [
            'items' => [
                ['product_variant_id' => $inactiveVariant->id, 'quantity' => 1],
            ],
        ]);
        $this->assertFalse($inactiveResult->isValid());
        $this->assertContains('Inactive products cannot be added to a new order.', $inactiveResult->errors());

        $unavailableResult = app(OrderProposalValidator::class)->validate($business, [
            'items' => [
                ['product_variant_id' => $unavailableVariant->id, 'quantity' => 1],
            ],
        ]);
        $this->assertFalse($unavailableResult->isValid());
        $this->assertContains('Unavailable variants cannot be added to a new order.', $unavailableResult->errors());

        // No silent substitution onto the active variant.
        $this->assertSame(0, Order::query()->count());
        $this->assertTrue(
            app(OrderProposalValidator::class)->validate($business, [
                'items' => [
                    ['product_variant_id' => $activeVariant->id, 'quantity' => 1],
                ],
            ])->isValid()
        );
    }

    public function test_price_total_and_business_id_tampering_are_rejected(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.25');

        $priceTamper = app(OrderProposalValidator::class)->validate($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 3,
                    'unit_price' => '1.00',
                    'line_total' => '1.00',
                ],
            ],
            'subtotal' => '1.00',
            'total' => '1.00',
            'currency' => 'USD',
        ]);

        $this->assertFalse($priceTamper->isValid());
        $this->assertNotEmpty($priceTamper->errors());
        $this->assertTrue(
            collect($priceTamper->errors())->contains(
                fn (string $error): bool => str_contains($error, 'catalog') || str_contains($error, 'currency')
            )
        );

        $businessTamper = app(OrderProposalValidator::class)->validate($business, [
            'business_id' => 999,
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
        ]);

        $this->assertFalse($businessTamper->isValid());
        $this->assertContains(
            'Proposal must not supply a business_id; business context is resolved server-side.',
            $businessTamper->errors()
        );

        $statusTamper = app(OrderProposalValidator::class)->validate($business, [
            'status' => 'confirmed',
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
        ]);

        $this->assertFalse($statusTamper->isValid());
        $this->assertContains('Proposal must not supply order status.', $statusTamper->errors());
        $this->assertSame(0, Order::query()->count());
    }

    public function test_invalid_quantity_is_rejected(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');

        foreach ([0, -1, '1.5', 'abc'] as $quantity) {
            $result = app(OrderProposalValidator::class)->validate($business, [
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => $quantity],
                ],
            ]);

            $this->assertFalse($result->isValid(), 'Expected invalid for quantity '.var_export($quantity, true));
        }
    }

    public function test_matching_echoed_catalog_prices_are_accepted_and_server_totals_win(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '19.99');

        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 2,
                    'unit_price' => '19.99',
                    'line_total' => '39.98',
                ],
            ],
            'subtotal' => '39.98',
            'total' => '39.98',
            'currency' => 'LKR',
            'idempotency_key' => 'echo-prices',
        ], ['user' => $user]);

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('19.99', $order->items->first()->unit_price);
        $this->assertSame('39.98', $order->total);
        $this->assertSame('LKR', $order->currency);
    }

    public function test_create_draft_path_still_works_after_shared_resolver_extract(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '25.00');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'draft-after-task29',
        ]);

        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertSame('25.00', $order->total);
        $this->assertNull($order->proposal_payload);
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
}
