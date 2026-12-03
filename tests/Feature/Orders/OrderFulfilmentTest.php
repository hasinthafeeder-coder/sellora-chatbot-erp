<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Fulfilment\Enums\FulfilmentBatchStatus;
use App\Domain\Fulfilment\Enums\OrderFulfilmentState;
use App\Domain\Fulfilment\Exceptions\FulfilmentException;
use App\Domain\Fulfilment\Models\FulfilmentBatch;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 32 Phase B — fulfilment (Decision 7 / spec §7.2).
 */
class OrderFulfilmentTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_confirm_then_fulfil_deducts_stock_via_issue_movements(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Fulfil Shop', 'fulfil-shop');
        $this->seedStock($business, $variant, 10, 'fulfil-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 4, 'fulfil-order-1');

        $movementsBefore = StockMovement::query()->count();
        $this->assertSame(10, $variant->fresh()->stock_quantity);

        $item = $order->items->first();
        $batch = app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 4]],
            'idempotency_key' => 'fulfil-batch-1',
        ]);

        $this->assertSame(FulfilmentBatchStatus::Completed, $batch->status);
        $this->assertSame($business->id, $batch->business_id);
        $this->assertSame($user->id, $batch->created_by_user_id);
        $this->assertCount(1, $batch->lines);

        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertSame($movementsBefore + 1, StockMovement::query()->count());

        $line = $batch->lines->first();
        $movement = StockMovement::query()->findOrFail($line->stock_movement_id);
        $this->assertSame(StockMovementType::Issue, $movement->movement_type);
        $this->assertSame(-4, (int) $movement->quantity_delta);
        $this->assertSame(6, (int) $movement->resulting_quantity);
        $this->assertSame("fulfilment:{$batch->id}:line:{$item->id}", $movement->reference);

        $order = $order->fresh(['items']);
        $this->assertSame(4, $order->items->first()->fulfilled_quantity);
        $this->assertTrue($order->isFullyFulfilled());
        $this->assertSame(OrderFulfilmentState::Completed, $order->fulfilmentState());
    }

    public function test_partial_fulfilment_then_second_batch_completes(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Partial Shop', 'partial-shop');
        $this->seedStock($business, $variant, 10, 'partial-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 5, 'partial-order-1');
        $item = $order->items->first();

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
            'idempotency_key' => 'partial-batch-1',
        ]);

        $order = $order->fresh(['items']);
        $this->assertTrue($order->isPartiallyFulfilled());
        $this->assertFalse($order->isFullyFulfilled());
        $this->assertSame(3, $order->outstandingQuantity());
        $this->assertSame(OrderFulfilmentState::Partial, $order->fulfilmentState());
        $this->assertSame(8, $variant->fresh()->stock_quantity);

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 3]],
            'idempotency_key' => 'partial-batch-2',
        ]);

        $order = $order->fresh(['items']);
        $this->assertTrue($order->isFullyFulfilled());
        $this->assertSame(0, $order->outstandingQuantity());
        $this->assertSame(OrderFulfilmentState::Completed, $order->fulfilmentState());
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(2, FulfilmentBatch::query()->where('order_id', $order->id)->count());
        $this->assertSame(2, StockMovement::query()->where('movement_type', StockMovementType::Issue->value)->count());
    }

    public function test_over_fulfilment_is_rejected_and_stock_unchanged(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Over Shop', 'over-shop');
        $this->seedStock($business, $variant, 10, 'over-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 3, 'over-order-1');
        $item = $order->items->first();

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
            'idempotency_key' => 'over-batch-1',
        ]);

        $movements = StockMovement::query()->count();
        $batches = FulfilmentBatch::query()->count();

        try {
            app(FulfilmentService::class)->fulfil($business, $order, $user, [
                'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
                'idempotency_key' => 'over-batch-2',
            ]);
            $this->fail('Expected FulfilmentException');
        } catch (FulfilmentException) {
            // expected
        }

        $this->assertSame(8, $variant->fresh()->stock_quantity);
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame($batches, FulfilmentBatch::query()->count());
        $this->assertSame(2, $item->fresh()->fulfilled_quantity);
    }

    public function test_insufficient_stock_rolls_back_whole_batch(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Short Shop', 'short-shop');
        $this->seedStock($business, $variant, 5, 'short-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 4, 'short-order-1');
        $item = $order->items->first();

        // Stock drained between confirm and fulfilment (confirmation never reserved it).
        app(StockMovementService::class)->issue($business, $variant, [
            'quantity' => 3,
            'reference' => 'manual:other-sale',
        ]);
        $movements = StockMovement::query()->count();

        try {
            app(FulfilmentService::class)->fulfil($business, $order, $user, [
                'lines' => [['order_item_id' => $item->id, 'quantity' => 4]],
            ]);
            $this->fail('Expected FulfilmentException');
        } catch (FulfilmentException) {
            // expected
        }

        $this->assertSame(2, $variant->fresh()->stock_quantity);
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(0, FulfilmentBatch::query()->count());
        $this->assertSame(0, $item->fresh()->fulfilled_quantity);
    }

    public function test_fulfil_before_confirm_is_rejected(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Early Shop', 'early-shop');
        $this->seedStock($business, $variant, 10, 'early-open-1');

        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 2]],
            'user' => $user,
            'idempotency_key' => 'early-order-1',
        ]);
        $item = $draft->items->first();
        $movements = StockMovement::query()->count();

        try {
            app(FulfilmentService::class)->fulfil($business, $draft, $user, [
                'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
            ]);
            $this->fail('Expected FulfilmentException');
        } catch (FulfilmentException) {
            // expected
        }

        $this->assertSame(10, $variant->fresh()->stock_quantity);
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(0, FulfilmentBatch::query()->count());
    }

    public function test_non_positive_quantity_is_rejected(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Zero Shop', 'zero-shop');
        $this->seedStock($business, $variant, 10, 'zero-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'zero-order-1');
        $item = $order->items->first();

        foreach ([0, -1, '1.5', 'abc'] as $quantity) {
            try {
                app(FulfilmentService::class)->fulfil($business, $order, $user, [
                    'lines' => [['order_item_id' => $item->id, 'quantity' => $quantity]],
                ]);
                $this->fail('Expected FulfilmentException for '.var_export($quantity, true));
            } catch (FulfilmentException) {
                // expected
            }
        }

        $this->assertSame(10, $variant->fresh()->stock_quantity);
        $this->assertSame(0, FulfilmentBatch::query()->count());
    }

    public function test_idempotent_retry_with_same_key_does_not_issue_stock_twice(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Idem Shop', 'idem-shop');
        $this->seedStock($business, $variant, 10, 'idem-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 4, 'idem-order-1');
        $item = $order->items->first();

        $payload = [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 3]],
            'idempotency_key' => 'idem-batch-1',
        ];

        $first = app(FulfilmentService::class)->fulfil($business, $order, $user, $payload);
        $movements = StockMovement::query()->count();
        $second = app(FulfilmentService::class)->fulfil($business, $order->fresh(), $user, $payload);

        $this->assertSame($first->id, $second->id);
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(1, FulfilmentBatch::query()->count());
        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(3, $item->fresh()->fulfilled_quantity);
    }

    public function test_idempotent_retry_with_different_payload_is_rejected(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Mismatch Shop', 'mismatch-shop');
        $this->seedStock($business, $variant, 10, 'mismatch-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 5, 'mismatch-order-1');
        $item = $order->items->first();

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
            'idempotency_key' => 'mismatch-batch-1',
        ]);

        try {
            app(FulfilmentService::class)->fulfil($business, $order->fresh(), $user, [
                'lines' => [['order_item_id' => $item->id, 'quantity' => 3]],
                'idempotency_key' => 'mismatch-batch-1',
            ]);
            $this->fail('Expected FulfilmentException');
        } catch (FulfilmentException) {
            // expected
        }

        $this->assertSame(8, $variant->fresh()->stock_quantity);
        $this->assertSame(1, FulfilmentBatch::query()->count());
    }

    public function test_cross_tenant_http_fulfil_is_forbidden(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'fulfil-a');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'fulfil-b');
        $this->seedStock($businessA, $variantA, 10, 'cross-open-1');
        $order = $this->confirmedOrder($businessA, $userA, $variantA, 2, 'cross-order-1');
        $item = $order->items->first();

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('orders.fulfil', $order), [
                'lines' => [['order_item_id' => $item->id, 'quantity' => 2]],
            ])
            ->assertForbidden();

        $this->assertSame(10, $variantA->fresh()->stock_quantity);
        $this->assertSame(0, FulfilmentBatch::query()->count());
    }

    public function test_service_rejects_order_from_another_business(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Svc A', 'svc-a');
        [, $businessB] = $this->memberWithBusiness('Svc B', 'svc-b');
        $this->seedStock($businessA, $variantA, 10, 'svc-open-1');
        $order = $this->confirmedOrder($businessA, $userA, $variantA, 2, 'svc-order-1');
        $item = $order->items->first();

        $this->expectException(FulfilmentException::class);

        app(FulfilmentService::class)->fulfil($businessB, $order, $userA, [
            'lines' => [['order_item_id' => $item->id, 'quantity' => 1]],
        ]);
    }

    public function test_http_fulfil_works_and_show_renders_fulfilment_section(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Http Fulfil', 'http-fulfil');
        $this->seedStock($business, $variant, 10, 'http-open-1');
        $order = $this->confirmedOrder($business, $user, $variant, 4, 'http-order-1');
        $item = $order->items->first();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Fulfilment')
            ->assertSee('Fulfil &amp; issue stock', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('orders.fulfil', $order), [
                'idempotency_key' => 'http-batch-1',
                'lines' => [['order_item_id' => $item->id, 'quantity' => '3']],
            ])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('success');

        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(3, $item->fresh()->fulfilled_quantity);

        // Over-fulfilment via HTTP surfaces an error and changes nothing.
        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('orders.fulfil', $order), [
                'idempotency_key' => 'http-batch-2',
                'lines' => [['order_item_id' => $item->id, 'quantity' => '5']],
            ])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHasErrors('fulfil');

        $this->assertSame(7, $variant->fresh()->stock_quantity);
    }

    public function test_confirm_still_does_not_create_stock_movements(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Confirm Only', 'confirm-only');
        $this->seedStock($business, $variant, 6, 'confirm-only-open');

        $movements = StockMovement::query()->count();
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'confirm-only-order');

        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertSame(0, FulfilmentBatch::query()->count());
        $this->assertSame(0, $order->items->first()->fulfilled_quantity);
        $this->assertSame(OrderFulfilmentState::None, $order->fulfilmentState());
    }

    private function confirmedOrder(Business $business, User $user, ProductVariant $variant, int $quantity, string $key): Order
    {
        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => $quantity]],
            'user' => $user,
            'idempotency_key' => $key,
        ]);

        return app(OrderService::class)->confirm($business, $draft, $user)->load('items');
    }

    private function seedStock(Business $business, ProductVariant $variant, int $quantity, string $key): void
    {
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => $quantity,
            'idempotency_key' => $key,
        ]);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(string $name, string $slug): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROD-'.$slug,
            'name' => 'Test Product',
            'description' => null,
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'VAR-'.$slug,
            'name' => 'Default',
            'price' => '100.00',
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

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
