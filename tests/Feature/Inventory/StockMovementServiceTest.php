<?php

namespace Tests\Feature\Inventory;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Exceptions\InventoryException;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\LegacyStockBackfill;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Inventory\Support\ProductVariantStockMutator;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductKnowledgeService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class StockMovementServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_opening_balance_and_receipt_update_stock_and_history(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $opening = $service->openingBalance($business, $variant, [
            'quantity' => 10,
            'reason' => 'Initial stock',
            'user' => $user,
            'idempotency_key' => 'open-1',
        ]);

        $receipt = $service->receive($business, $variant, [
            'quantity' => 5,
            'reason' => 'Supplier delivery',
            'user' => $user,
            'idempotency_key' => 'recv-1',
        ]);

        $this->assertSame(10, $opening->quantity_delta);
        $this->assertSame(10, $opening->resulting_quantity);
        $this->assertSame(StockMovementType::OpeningBalance, $opening->movement_type);
        $this->assertSame(5, $receipt->quantity_delta);
        $this->assertSame(15, $receipt->resulting_quantity);
        $this->assertSame(15, $variant->fresh()->stock_quantity);
        $this->assertSame(2, StockMovement::query()->count());
    }

    public function test_issue_and_adjustment_update_stock(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $service->openingBalance($business, $variant, [
            'quantity' => 20,
            'user' => $user,
            'idempotency_key' => 'open-2',
        ]);

        $issue = $service->issue($business, $variant, [
            'quantity' => 4,
            'reason' => 'Damaged goods',
            'user' => $user,
            'idempotency_key' => 'issue-1',
        ]);

        $adjustUp = $service->adjust($business, $variant, [
            'quantity_delta' => 2,
            'reason' => 'Count correction',
            'user' => $user,
            'idempotency_key' => 'adj-1',
        ]);

        $adjustDown = $service->adjust($business, $variant, [
            'quantity_delta' => -3,
            'reason' => 'Shrinkage',
            'user' => $user,
            'idempotency_key' => 'adj-2',
        ]);

        $this->assertSame(-4, $issue->quantity_delta);
        $this->assertSame(16, $issue->resulting_quantity);
        $this->assertSame(18, $adjustUp->resulting_quantity);
        $this->assertSame(15, $adjustDown->resulting_quantity);
        $this->assertSame(15, $variant->fresh()->stock_quantity);
    }

    public function test_rejects_negative_stock(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $service->openingBalance($business, $variant, [
            'quantity' => 2,
            'idempotency_key' => 'open-neg',
        ]);

        $this->expectException(InventoryException::class);
        $this->expectExceptionMessage('Stock quantity cannot become negative.');

        $service->issue($business, $variant, [
            'quantity' => 3,
            'idempotency_key' => 'issue-neg',
        ]);
    }

    public function test_rejects_variant_from_another_business(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB, $variantB] = $this->variantFixture('Shop B', 'shop-b');
        $service = app(StockMovementService::class);

        $this->expectException(InventoryException::class);
        $this->expectExceptionMessage('Variant does not belong to this business.');

        $service->receive($businessA, $variantB, [
            'quantity' => 1,
            'idempotency_key' => 'cross-biz',
        ]);
    }

    public function test_rejects_adjustment_without_reason(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $service->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'open-adj',
        ]);

        $this->expectException(InventoryException::class);
        $this->expectExceptionMessage('A reason is required for stock adjustments.');

        $service->adjust($business, $variant, [
            'quantity_delta' => 1,
            'reason' => '   ',
            'idempotency_key' => 'adj-no-reason',
        ]);
    }

    public function test_idempotent_retry_does_not_duplicate_stock_changes(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $first = $service->receive($business, $variant, [
            'quantity' => 7,
            'idempotency_key' => 'idem-recv',
        ]);
        $second = $service->receive($business, $variant, [
            'quantity' => 7,
            'reason' => 'Different reason on identical replay',
            'idempotency_key' => 'idem-recv',
        ]);

        $this->assertTrue($first->is($second));
        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_idempotent_replay_with_different_variant_is_rejected(): void
    {
        [$user, $business, $variantA] = $this->variantFixture();
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'P-shop-a-2',
            'name' => 'Second Product',
            'is_active' => true,
        ]);
        $variantB = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'V-shop-a-2',
            'name' => 'Alt',
            'price' => '50.00',
            'is_available' => true,
        ]);
        $service = app(StockMovementService::class);

        $service->receive($business, $variantA, [
            'quantity' => 3,
            'user' => $user,
            'idempotency_key' => 'idem-variant',
        ]);

        try {
            $service->receive($business, $variantB, [
                'quantity' => 3,
                'user' => $user,
                'idempotency_key' => 'idem-variant',
            ]);
            $this->fail('Expected mismatched variant replay to be rejected.');
        } catch (InventoryException $exception) {
            $this->assertSame(
                'Idempotency key was already used for a different stock movement.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(3, $variantA->fresh()->stock_quantity);
        $this->assertSame(0, $variantB->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_idempotent_replay_with_different_movement_type_is_rejected(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $service->receive($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'idem-type',
        ]);

        try {
            $service->openingBalance($business, $variant, [
                'quantity' => 5,
                'idempotency_key' => 'idem-type',
            ]);
            $this->fail('Expected mismatched type replay to be rejected.');
        } catch (InventoryException $exception) {
            $this->assertSame(
                'Idempotency key was already used for a different stock movement.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(
            StockMovementType::Receipt,
            StockMovement::query()->first()->movement_type,
        );
    }

    public function test_idempotent_replay_with_different_quantity_is_rejected(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $service->receive($business, $variant, [
            'quantity' => 4,
            'idempotency_key' => 'idem-qty',
        ]);

        try {
            $service->receive($business, $variant, [
                'quantity' => 9,
                'idempotency_key' => 'idem-qty',
            ]);
            $this->fail('Expected mismatched quantity replay to be rejected.');
        } catch (InventoryException $exception) {
            $this->assertSame(
                'Idempotency key was already used for a different stock movement.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(4, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_idempotent_replay_rejects_issue_quantity_sign_mismatch(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        $service->openingBalance($business, $variant, [
            'quantity' => 10,
            'idempotency_key' => 'open-sign',
        ]);
        $service->issue($business, $variant, [
            'quantity' => 2,
            'idempotency_key' => 'idem-sign',
        ]);

        try {
            $service->adjust($business, $variant, [
                'quantity_delta' => 2,
                'reason' => 'Would flip sign if accepted',
                'idempotency_key' => 'idem-sign',
            ]);
            $this->fail('Expected signed quantity mismatch replay to be rejected.');
        } catch (InventoryException $exception) {
            $this->assertSame(
                'Idempotency key was already used for a different stock movement.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(8, $variant->fresh()->stock_quantity);
        $this->assertSame(2, StockMovement::query()->count());
    }

    public function test_idempotency_key_is_scoped_per_business(): void
    {
        [$userA, $businessA, $variantA] = $this->variantFixture('Shop A', 'shop-a');
        [$userB, $businessB, $variantB] = $this->variantFixture('Shop B', 'shop-b');
        $service = app(StockMovementService::class);

        $movementA = $service->receive($businessA, $variantA, [
            'quantity' => 4,
            'user' => $userA,
            'idempotency_key' => 'shared-key',
        ]);
        $movementB = $service->receive($businessB, $variantB, [
            'quantity' => 6,
            'user' => $userB,
            'idempotency_key' => 'shared-key',
        ]);

        $this->assertFalse($movementA->is($movementB));
        $this->assertSame(4, $variantA->fresh()->stock_quantity);
        $this->assertSame(6, $variantB->fresh()->stock_quantity);
        $this->assertSame(2, StockMovement::query()->count());
        $this->assertSame(1, StockMovement::query()->where('business_id', $businessA->id)->count());
        $this->assertSame(1, StockMovement::query()->where('business_id', $businessB->id)->count());
    }

    public function test_movement_history_cannot_be_edited_or_deleted(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $movement = app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 3,
            'idempotency_key' => 'open-append',
        ]);

        try {
            $movement->reason = 'tampered';
            $movement->save();
            $this->fail('Expected update to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        try {
            $movement->delete();
            $this->fail('Expected delete to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }

        $this->assertNull($movement->fresh()->reason);
        $this->assertSame(3, $movement->fresh()->resulting_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_movement_and_quantity_roll_back_atomically_on_failure(): void
    {
        [, $business, $variant] = $this->variantFixture();
        $service = app(StockMovementService::class);

        ProductVariant::saving(function (ProductVariant $model): void {
            if ($model->exists && $model->isDirty('stock_quantity') && ProductVariantStockMutator::isAllowed()) {
                throw new RuntimeException('Forced failure after movement insert.');
            }
        });

        try {
            $service->receive($business, $variant, [
                'quantity' => 4,
                'idempotency_key' => 'atomic-fail',
            ]);
            $this->fail('Expected receive to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Forced failure', $exception->getMessage());
        }

        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_existing_stock_quantities_survive_legacy_backfill(): void
    {
        [, $business, $variant] = $this->variantFixture();

        ProductVariantStockMutator::run(function () use ($variant): void {
            $variant->stock_quantity = 12;
            $variant->save();
        });

        $this->assertSame(12, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());

        $created = app(LegacyStockBackfill::class)->run();
        $this->assertSame(1, $created);
        $this->assertSame(12, $variant->fresh()->stock_quantity);

        $movement = StockMovement::query()->first();
        $this->assertNotNull($movement);
        $this->assertSame(StockMovementType::OpeningBalance, $movement->movement_type);
        $this->assertSame(12, $movement->quantity_delta);
        $this->assertSame(12, $movement->resulting_quantity);
        $this->assertSame(StockMovementService::LEGACY_OPENING_REFERENCE, $movement->reference);

        $this->assertSame(0, app(LegacyStockBackfill::class)->run());
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(12, $variant->fresh()->stock_quantity);
    }

    public function test_product_and_ai_catalog_reads_remain_compatible(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 9,
            'idempotency_key' => 'ai-compat',
        ]);

        app(BusinessContext::class)->resolve($user, $business->id);
        $catalog = app(ProductKnowledgeService::class)->authoritativeCatalog();
        $prompt = app(ProductKnowledgeService::class)->toPromptContext();

        $this->assertSame(9, $catalog['products'][0]['variants'][0]['stock_quantity']);
        $this->assertStringContainsString('stock=9', $prompt);
        $this->assertSame(9, $variant->fresh()->stock_quantity);
    }

    public function test_direct_stock_mutation_is_blocked(): void
    {
        [, , $variant] = $this->variantFixture();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Stock quantity may only be changed through the inventory domain.');

        $variant->stock_quantity = 99;
        $variant->save();
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function variantFixture(string $name = 'Shop A', string $slug = 'shop-a'): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'P-'.$slug,
            'name' => $name.' Product',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'V-'.$slug,
            'name' => 'Default',
            'price' => '100.00',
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
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }
}
