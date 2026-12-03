<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderInsufficientStockException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 32 Phase A — staff order confirmation (LD-1 / Decisions 1–5, 8, 12).
 *
 * Confirmation freezes commercial terms and checks live stock without deducting
 * inventory. Stock is issued only at fulfilment.
 */
class OrderConfirmTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_confirm_draft_and_proposed_orders(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Confirm Shop', 'confirm-shop', '100.00');
        $this->seedStock($business, $variant, 10, 'confirm-open-1');

        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-draft-1',
        ]);

        $proposed = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'idempotency_key' => 'confirm-proposed-1',
        ], ['user' => $user]);

        $confirmedDraft = app(OrderService::class)->confirm($business, $draft, $user);
        $confirmedProposed = app(OrderService::class)->confirm($business, $proposed, $user);

        $this->assertSame(OrderStatus::Confirmed, $confirmedDraft->status);
        $this->assertNotNull($confirmedDraft->confirmed_at);
        $this->assertSame($user->id, $confirmedDraft->confirmed_by_user_id);

        $this->assertSame(OrderStatus::Confirmed, $confirmedProposed->status);
        $this->assertNotNull($confirmedProposed->confirmed_at);
        $this->assertSame($user->id, $confirmedProposed->confirmed_by_user_id);
    }

    public function test_confirmation_does_not_change_stock_or_create_stock_movements(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Stock Safe Confirm', 'stock-safe-confirm', '50.00');
        $this->seedStock($business, $variant, 8, 'confirm-stock-open');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 3],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-no-stock-move',
        ]);

        $movementsBefore = StockMovement::query()->count();

        app(OrderService::class)->confirm($business, $order, $user);

        $this->assertSame(8, $variant->fresh()->stock_quantity);
        $this->assertSame($movementsBefore, StockMovement::query()->count());
        $this->assertSame(0, StockMovement::query()->where('reference', 'like', 'order:%')->count());
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);
    }

    public function test_idempotent_double_confirm_preserves_confirmed_at_and_actor(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Idem Confirm', 'idem-confirm', '75.00');
        $this->seedStock($business, $variant, 5, 'idem-confirm-open');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-idem-1',
        ]);

        $first = app(OrderService::class)->confirm($business, $order, $user);
        $confirmedAt = $first->confirmed_at?->toJSON();
        $confirmedBy = $first->confirmed_by_user_id;

        $this->travel(5)->seconds();

        $second = app(OrderService::class)->confirm($business, $order->fresh(), $user);

        $this->assertSame(OrderStatus::Confirmed, $second->status);
        $this->assertSame($confirmedAt, $second->confirmed_at?->toJSON());
        $this->assertSame($confirmedBy, $second->confirmed_by_user_id);
        $this->assertSame(1, Order::query()->where('status', OrderStatus::Confirmed->value)->count());
    }

    public function test_insufficient_stock_rejects_confirm_and_dedups_staff_inbox(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shortfall Shop', 'shortfall-shop', '40.00');
        $this->seedStock($business, $variant, 1, 'shortfall-open');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 3],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-shortfall-1',
        ]);

        try {
            app(OrderService::class)->confirm($business, $order, $user);
            $this->fail('Expected OrderInsufficientStockException');
        } catch (OrderInsufficientStockException $exception) {
            $this->assertNotEmpty($exception->shortfalls());
        }

        $order->refresh();
        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertNull($order->confirmed_at);
        $this->assertNull($order->confirmed_by_user_id);
        $this->assertSame(1, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StaffInboxItem::query()->count());

        try {
            app(OrderService::class)->confirm($business, $order, $user);
            $this->fail('Expected OrderInsufficientStockException on retry');
        } catch (OrderInsufficientStockException) {
            // expected
        }

        $this->assertSame(1, StaffInboxItem::query()->count());
        $this->assertSame(OrderStatus::Draft, $order->fresh()->status);
    }

    public function test_cross_tenant_cannot_confirm_another_business_order(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a-confirm', '90.00');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-confirm');
        $this->seedStock($businessA, $variantA, 5, 'cross-tenant-open');

        $order = app(OrderService::class)->createDraft($businessA, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'user' => $userA,
            'idempotency_key' => 'confirm-cross-a',
        ]);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('orders.confirm', $order))
            ->assertForbidden();

        $this->assertSame(OrderStatus::Draft, $order->fresh()->status);
        $this->assertNull($order->fresh()->confirmed_at);
    }

    public function test_guest_and_user_without_membership_cannot_confirm(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Auth Confirm', 'auth-confirm', '60.00');
        $this->seedStock($business, $variant, 4, 'auth-confirm-open');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-auth-1',
        ]);

        $this->post(route('orders.confirm', $order))
            ->assertRedirect(route('sign-in'));

        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->post(route('orders.confirm', $order))
            ->assertForbidden();

        $this->assertSame(OrderStatus::Draft, $order->fresh()->status);
    }

    public function test_price_snapshots_unchanged_after_catalog_change_then_confirm(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Snap Confirm', 'snap-confirm', '500.00', 'SNAP-C1', 'Snap Product');
        $this->seedStock($business, $variant, 3, 'snap-confirm-open');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-snap-1',
        ]);

        $this->assertSame('500.00', $order->items->first()->unit_price);
        $this->assertSame('1000.00', $order->total);

        $variant->update(['price' => '999.00']);
        $variant->product->update(['name' => 'Renamed After Create']);

        $confirmed = app(OrderService::class)->confirm($business, $order, $user);
        $confirmed->load('items');
        $item = $confirmed->items->first();

        $this->assertSame(OrderStatus::Confirmed, $confirmed->status);
        $this->assertSame('Snap Product', $item->product_name);
        $this->assertSame('SNAP-C1', $item->sku);
        $this->assertSame('500.00', $item->unit_price);
        $this->assertSame('1000.00', $item->line_total);
        $this->assertSame('1000.00', $confirmed->subtotal);
        $this->assertSame('1000.00', $confirmed->total);
    }

    public function test_delivery_fee_snapshotted_from_knowledge_and_not_rewritten_later(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Fee Confirm', 'fee-confirm', '200.00');
        $this->seedStock($business, $variant, 5, 'fee-confirm-open');

        app(BusinessKnowledgeService::class)->upsert($business, [
            'delivery_fee_amount' => '250.00',
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'user' => $user,
            'idempotency_key' => 'confirm-fee-1',
        ]);

        $this->assertSame('200.00', $order->subtotal);
        $this->assertSame('250.00', $order->delivery_fee_amount);
        $this->assertSame('450.00', $order->total);

        app(BusinessKnowledgeService::class)->upsert($business, [
            'delivery_fee_amount' => '999.00',
        ]);

        $confirmed = app(OrderService::class)->confirm($business, $order, $user);

        $this->assertSame(OrderStatus::Confirmed, $confirmed->status);
        $this->assertSame('200.00', $confirmed->subtotal);
        $this->assertSame('250.00', $confirmed->delivery_fee_amount);
        $this->assertSame('450.00', $confirmed->total);
    }

    public function test_http_confirm_route_works_for_authorized_member(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Http Confirm', 'http-confirm', '120.00');
        $this->seedStock($business, $variant, 6, 'http-confirm-open');

        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'customer_name' => 'HTTP Customer',
            'idempotency_key' => 'confirm-http-1',
        ], ['user' => $user]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('orders.confirm', $order))
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertNotNull($order->confirmed_at);
        $this->assertSame($user->id, $order->confirmed_by_user_id);
        $this->assertSame(6, $variant->fresh()->stock_quantity);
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

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
