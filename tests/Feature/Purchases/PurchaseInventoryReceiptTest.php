<?php

namespace Tests\Feature\Purchases;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Support\ProductVariantStockMutator;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Purchases\Enums\PurchaseStatus;
use App\Domain\Purchases\Exceptions\PurchaseException;
use App\Domain\Purchases\Models\Purchase;
use App\Domain\Purchases\Models\PurchaseItem;
use App\Domain\Purchases\Services\PurchaseService;
use App\Domain\Suppliers\Models\Supplier;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Task 27 — Purchases and inventory receipt: domain, HTTP, stock integrity, tenancy.
 */
class PurchaseInventoryReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authorized_member_can_create_and_view_draft_purchase(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $supplier = $this->createSupplier($business, 'Lanka Supply');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('purchases.index'))
            ->assertOk()
            ->assertSee('Purchases', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('purchases.store'), [
                'supplier_id' => $supplier->id,
                'notes' => 'October restock',
                'items' => [
                    [
                        'product_variant_id' => $variant->id,
                        'quantity' => 5,
                        'unit_cost' => '12.50',
                    ],
                ],
            ])
            ->assertRedirect();

        $purchase = Purchase::query()->first();
        $this->assertNotNull($purchase);
        $this->assertSame($business->id, $purchase->business_id);
        $this->assertSame($supplier->id, $purchase->supplier_id);
        $this->assertSame(PurchaseStatus::Draft, $purchase->status);
        $this->assertSame('62.50', (string) $purchase->total);
        $this->assertSame('LKR', $purchase->currency);
        $this->assertNull($purchase->received_at);
        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());

        $item = PurchaseItem::query()->first();
        $this->assertNotNull($item);
        $this->assertSame('12.50', (string) $item->unit_cost);
        $this->assertSame('62.50', (string) $item->line_total);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('purchases.show', $purchase))
            ->assertOk()
            ->assertSee('Lanka Supply', false)
            ->assertSee('12.50', false);
    }

    public function test_purchase_without_supplier_is_allowed(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');

        $purchase = app(PurchaseService::class)->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 2,
                    'unit_cost' => '3.00',
                ],
            ],
            'user' => $user,
        ]);

        $this->assertNull($purchase->supplier_id);
        $this->assertSame('6.00', (string) $purchase->total);
    }

    public function test_rejects_cross_business_supplier_and_variant(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        [, $businessB, $variantB] = $this->memberWithVariant('Shop B', 'shop-b', '20.00', 'VAR-B');
        $supplierB = $this->createSupplier($businessB, 'Foreign Supplier');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'supplier_id' => $supplierB->id,
                'items' => [
                    [
                        'product_variant_id' => $variantA->id,
                        'quantity' => 1,
                        'unit_cost' => '5.00',
                    ],
                ],
            ])
            ->assertRedirect(route('purchases.create'))
            ->assertSessionHasErrors('items');

        $this->assertSame(0, Purchase::query()->count());

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'items' => [
                    [
                        'product_variant_id' => $variantB->id,
                        'quantity' => 1,
                        'unit_cost' => '5.00',
                    ],
                ],
            ])
            ->assertRedirect(route('purchases.create'))
            ->assertSessionHasErrors('items');

        $this->assertSame(0, Purchase::query()->count());
    }

    public function test_rejects_invalid_quantities_and_monetary_inputs(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'items' => [
                    [
                        'product_variant_id' => $variant->id,
                        'quantity' => 0,
                        'unit_cost' => '5.00',
                    ],
                ],
            ])
            ->assertRedirect(route('purchases.create'))
            ->assertSessionHasErrors('items.0.quantity');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'items' => [
                    [
                        'product_variant_id' => $variant->id,
                        'quantity' => 1,
                        'unit_cost' => '-1.00',
                    ],
                ],
            ])
            ->assertRedirect(route('purchases.create'))
            ->assertSessionHasErrors('items.0.unit_cost');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'items' => [
                    [
                        'product_variant_id' => $variant->id,
                        'quantity' => 1,
                        'unit_cost' => '1.999',
                    ],
                ],
            ])
            ->assertRedirect(route('purchases.create'))
            ->assertSessionHasErrors('items.0.unit_cost');

        $this->assertSame(0, Purchase::query()->count());
    }

    public function test_receive_increases_stock_and_writes_ledger_with_purchase_reference(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $service = app(PurchaseService::class);

        $purchase = $service->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 4,
                    'unit_cost' => '8.25',
                ],
            ],
            'user' => $user,
        ]);

        $received = $service->receive($business, $purchase, $user);

        $this->assertSame(PurchaseStatus::Received, $received->status);
        $this->assertNotNull($received->received_at);
        $this->assertSame(4, $variant->fresh()->stock_quantity);

        $item = $purchase->items()->first();
        $movement = StockMovement::query()->first();
        $this->assertNotNull($movement);
        $this->assertSame(StockMovementType::Receipt, $movement->movement_type);
        $this->assertSame(4, $movement->quantity_delta);
        $this->assertSame(4, $movement->resulting_quantity);
        $this->assertSame($business->id, $movement->business_id);
        $this->assertSame($variant->id, $movement->product_variant_id);
        $this->assertSame($item->stockMovementReference(), $movement->reference);
        $this->assertSame($item->stockMovementIdempotencyKey(), $movement->idempotency_key);
        $this->assertSame($user->id, $movement->created_by_user_id);

        // Historical purchase cost retained; catalog cost_price not rewritten (COGS unlocked).
        $this->assertSame('8.25', (string) $item->fresh()->unit_cost);
        $this->assertSame('1.00', (string) $variant->fresh()->cost_price);
    }

    public function test_http_receive_path_updates_stock(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $purchase = app(PurchaseService::class)->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 3,
                    'unit_cost' => '2.00',
                ],
            ],
            'user' => $user,
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('purchases.receive', $purchase))
            ->assertRedirect(route('purchases.show', $purchase))
            ->assertSessionHas('success');

        $this->assertSame(PurchaseStatus::Received, $purchase->fresh()->status);
        $this->assertSame(3, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_repeated_receive_is_idempotent_and_does_not_double_stock(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $service = app(PurchaseService::class);

        $purchase = $service->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 6,
                    'unit_cost' => '1.50',
                ],
            ],
            'user' => $user,
        ]);

        $first = $service->receive($business, $purchase, $user);
        $second = $service->receive($business, $purchase->fresh(), $user);

        $this->assertTrue($first->is($second) || $first->id === $second->id);
        $this->assertSame(PurchaseStatus::Received, $second->status);
        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('purchases.receive', $purchase))
            ->assertRedirect(route('purchases.show', $purchase));

        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_receive_rolls_back_purchase_and_stock_on_failure(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $service = app(PurchaseService::class);

        $purchase = $service->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 5,
                    'unit_cost' => '4.00',
                ],
            ],
            'user' => $user,
        ]);

        ProductVariant::saving(function (ProductVariant $model): void {
            if ($model->exists && $model->isDirty('stock_quantity') && ProductVariantStockMutator::isAllowed()) {
                throw new RuntimeException('Forced failure after movement insert.');
            }
        });

        try {
            $service->receive($business, $purchase, $user);
            $this->fail('Expected receive to fail.');
        } catch (RuntimeException|PurchaseException $exception) {
            $this->assertTrue(
                str_contains($exception->getMessage(), 'Forced failure')
                || ($exception->getPrevious() !== null && str_contains($exception->getPrevious()->getMessage(), 'Forced failure'))
            );
        }

        $purchase->refresh();
        $this->assertSame(PurchaseStatus::Draft, $purchase->status);
        $this->assertNull($purchase->received_at);
        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_member_cannot_view_or_receive_another_business_purchase(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [$userB, $businessB, $variantB] = $this->memberWithVariant('Shop B', 'shop-b', '15.00', 'VAR-B');

        $purchaseB = app(PurchaseService::class)->createDraft($businessB, [
            'items' => [
                [
                    'product_variant_id' => $variantB->id,
                    'quantity' => 2,
                    'unit_cost' => '9.00',
                ],
            ],
            'user' => $userB,
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('purchases.show', $purchaseB))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('purchases.receive', $purchaseB))
            ->assertForbidden();

        $this->assertSame(PurchaseStatus::Draft, $purchaseB->fresh()->status);
        $this->assertSame(0, $variantB->fresh()->stock_quantity);
    }

    public function test_forged_business_id_cannot_create_or_transfer_purchase(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        // Body business_id is a BusinessContext selection hint; non-member forge → 403.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('purchases.store'), [
                'business_id' => $businessB->id,
                'items' => [
                    [
                        'product_variant_id' => $variantA->id,
                        'quantity' => 1,
                        'unit_cost' => '5.00',
                    ],
                ],
            ])
            ->assertForbidden();

        $this->assertSame(0, Purchase::query()->count());

        // Dual membership: prohibited ownership field must still block create.
        $this->attach($userA, $businessB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('purchases.create'))
            ->post(route('purchases.store'), [
                'business_id' => $businessB->id,
                'items' => [
                    [
                        'product_variant_id' => $variantA->id,
                        'quantity' => 1,
                        'unit_cost' => '5.00',
                    ],
                ],
            ])
            ->assertRedirect(route('purchases.create'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame(0, Purchase::query()->count());
        $this->assertSame(0, Purchase::query()->where('business_id', $businessB->id)->count());
    }

    public function test_platform_admin_without_membership_cannot_access_purchases(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $purchase = app(PurchaseService::class)->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 1,
                    'unit_cost' => '1.00',
                ],
            ],
        ]);

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('purchases.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->get(route('purchases.show', $purchase))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession($this->businessSession($business))
            ->post(route('purchases.store'), [
                'items' => [
                    [
                        'product_variant_id' => $variant->id,
                        'quantity' => 1,
                        'unit_cost' => '1.00',
                    ],
                ],
            ])
            ->assertForbidden();

        $this->assertSame(1, Purchase::query()->count());
    }

    public function test_guests_and_missing_business_context_are_rejected(): void
    {
        $this->get(route('purchases.index'))->assertRedirect(route('sign-in'));

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('purchases.index'))
            ->assertForbidden();
    }

    public function test_inactive_membership_cannot_access_purchases(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $purchase = app(PurchaseService::class)->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 1,
                    'unit_cost' => '1.00',
                ],
            ],
            'user' => $user,
        ]);

        BusinessMembership::query()
            ->where('user_id', $user->id)
            ->where('business_id', $business->id)
            ->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('purchases.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('purchases.receive', $purchase))
            ->assertForbidden();
    }

    public function test_receiving_purchase_does_not_alter_orders_or_existing_stock_behaviour(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');

        ProductVariantStockMutator::run(function () use ($variant): void {
            $variant->stock_quantity = 10;
            $variant->save();
        });

        $orderCountBefore = Order::query()->count();
        $stockBefore = (int) $variant->fresh()->stock_quantity;

        $purchase = app(PurchaseService::class)->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 2,
                    'unit_cost' => '7.00',
                ],
            ],
            'user' => $user,
        ]);

        app(PurchaseService::class)->receive($business, $purchase, $user);

        $this->assertSame($orderCountBefore, Order::query()->count());
        $this->assertSame($stockBefore + 2, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->where('movement_type', StockMovementType::Receipt)->count());
    }

    public function test_purchases_schema_includes_business_scope_and_decimal_costs(): void
    {
        $this->assertTrue(Schema::hasTable('purchases'));
        $this->assertTrue(Schema::hasTable('purchase_items'));
        $this->assertTrue(Schema::hasColumn('purchases', 'business_id'));
        $this->assertTrue(Schema::hasColumn('purchases', 'supplier_id'));
        $this->assertTrue(Schema::hasColumn('purchases', 'status'));
        $this->assertTrue(Schema::hasColumn('purchase_items', 'unit_cost'));
        $this->assertTrue(Schema::hasColumn('purchase_items', 'line_total'));
        $this->assertTrue(Schema::hasColumn('purchase_items', 'quantity'));
    }

    public function test_supplier_fk_prevents_hard_delete_when_referenced_by_purchase(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');
        $supplier = $this->createSupplier($business, 'Referenced Supplier');

        app(PurchaseService::class)->createDraft($business, [
            'supplier_id' => $supplier->id,
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 1,
                    'unit_cost' => '2.00',
                ],
            ],
            'user' => $user,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('suppliers')->where('id', $supplier->id)->delete();
    }

    public function test_money_precision_uses_fixed_scale(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Shop A', 'shop-a', '10.00');

        $purchase = app(PurchaseService::class)->createDraft($business, [
            'items' => [
                [
                    'product_variant_id' => $variant->id,
                    'quantity' => 3,
                    'unit_cost' => '10.1',
                ],
            ],
            'user' => $user,
        ]);

        $item = $purchase->items->first();
        $this->assertSame('10.10', (string) $item->unit_cost);
        $this->assertSame('30.30', (string) $item->line_total);
        $this->assertSame('30.30', (string) $purchase->total);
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

    private function createSupplier(Business $business, string $name): Supplier
    {
        return Supplier::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => null,
            'is_active' => true,
        ]);
    }
}
