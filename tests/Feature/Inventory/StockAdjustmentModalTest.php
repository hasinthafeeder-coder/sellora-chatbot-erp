<?php

namespace Tests\Feature\Inventory;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3D — Stock adjustment quick modal on the inventory index.
 *
 * Reuses inventory.movements.store, StoreStockMovementRequest, StockMovementPolicy,
 * and StockMovementService::adjust(). ui_context=modal only affects post-save redirect UX.
 */
class StockAdjustmentModalTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_inventory_index_exposes_adjustment_modal_with_full_page_fallback(): void
    {
        [$user, $business, $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('id="stock-adjust-'.$variant->id.'-title"', false)
            ->assertSee('name="ui_context"', false)
            ->assertSee('value="modal"', false)
            ->assertSee('name="movement_type"', false)
            ->assertSee('value="adjustment"', false)
            ->assertSee('name="ui_variant_id"', false)
            ->assertSee('value="'.$variant->id.'"', false)
            ->assertSee('x-on:click.prevent="show()"', false)
            ->assertSee('href="'.route('inventory.show', $variant).'"', false)
            ->assertSee('dataset.submitting', false)
            ->assertSee('Current stock', false)
            ->assertSee((string) $variant->stock_quantity, false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('inventory.show', $variant))
            ->assertOk()
            ->assertSee('action="'.route('inventory.movements.store', $variant).'"', false)
            ->assertSee('Record movement', false);
    }

    public function test_modal_adjustment_updates_stock_creates_audit_and_returns_to_index(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 10,
            'idempotency_key' => 'modal-open-1',
            'user' => $user,
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 3,
                'reason' => 'Cycle count correction',
                'reference' => 'CC-2026-01',
                'idempotency_key' => 'modal-adj-success',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHas('success', 'Stock movement recorded.');

        $variant->refresh();
        $this->assertSame(13, $variant->stock_quantity);

        $movement = StockMovement::query()
            ->where('idempotency_key', 'modal-adj-success')
            ->first();

        $this->assertNotNull($movement);
        $this->assertSame($business->id, $movement->business_id);
        $this->assertSame($variant->id, $movement->product_variant_id);
        $this->assertSame(StockMovementType::Adjustment, $movement->movement_type);
        $this->assertSame(3, $movement->quantity_delta);
        $this->assertSame(13, $movement->resulting_quantity);
        $this->assertSame('Cycle count correction', $movement->reason);
        $this->assertSame('CC-2026-01', $movement->reference);
        $this->assertSame($user->id, $movement->created_by_user_id);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('Stock movement recorded.', false)
            ->assertSee($variant->sku, false);
    }

    public function test_full_page_adjustment_still_redirects_to_show(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'full-open-1',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.show', $variant))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => -1,
                'reason' => 'Shrinkage',
                'idempotency_key' => 'full-adj-1',
            ])
            ->assertRedirect(route('inventory.show', $variant))
            ->assertSessionHas('success', 'Stock movement recorded.');

        $this->assertSame(4, $variant->fresh()->stock_quantity);
    }

    public function test_modal_rejects_zero_and_missing_quantity_delta(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 4,
            'idempotency_key' => 'modal-open-qty',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 0,
                'reason' => 'Should fail',
                'idempotency_key' => 'modal-adj-zero',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors('quantity_delta')
            ->assertSessionHasInput('ui_context', 'modal');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'reason' => 'Missing delta',
                'idempotency_key' => 'modal-adj-missing-delta',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors('quantity_delta');

        $this->assertSame(4, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_modal_rejects_missing_reason_and_preserves_old_input(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 8,
            'idempotency_key' => 'modal-open-reason',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 2,
                'reason' => '',
                'reference' => 'kept-ref',
                'idempotency_key' => 'modal-adj-no-reason',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors('reason')
            ->assertSessionHasInput([
                'quantity_delta' => '2',
                'reference' => 'kept-ref',
                'ui_context' => 'modal',
                'ui_variant_id' => (string) $variant->id,
            ]);

        $this->assertSame(8, $variant->fresh()->stock_quantity);
    }

    public function test_modal_validation_errors_reopen_matching_adjust_modal(): void
    {
        [$user, $business, $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->followingRedirects()
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 0,
                'reason' => 'Bad delta',
                'idempotency_key' => 'modal-adj-reopen',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertOk()
            ->assertSee('Could not adjust stock', false)
            ->assertSee('id="stock-adjust-'.$variant->id.'-title"', false)
            ->assertSee('x-init="show()"', false)
            ->assertSee('id="stock-adjust-'.$variant->id.'-quantity_delta-error"', false)
            ->assertSee('Bad delta', false);
    }

    public function test_modal_rejects_unsupported_movement_type(): void
    {
        [$user, $business, $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'transfer',
                'quantity_delta' => 1,
                'reason' => 'Not a real type',
                'idempotency_key' => 'modal-bad-type',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors('movement_type');

        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_modal_rejects_negative_resulting_stock(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 2,
            'idempotency_key' => 'modal-open-neg',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => -5,
                'reason' => 'Would go negative',
                'idempotency_key' => 'modal-adj-neg',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors('quantity_delta');

        $this->assertSame(2, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_modal_cannot_adjust_another_business_variant(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-modal');
        [, , $variantB] = $this->variantFixture('Shop B', 'shop-b-modal');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variantB), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 1,
                'reason' => 'Cross-business attempt',
                'idempotency_key' => 'modal-cross',
                'ui_context' => 'modal',
                'ui_variant_id' => $variantB->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, $variantB->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_modal_rejects_forged_business_id(): void
    {
        [$user, $business, $variant] = $this->variantFixture('Shop A', 'shop-a-forge');
        [, $otherBusiness] = $this->memberWithBusiness('Other Shop', 'other-shop-modal');
        app(BusinessService::class)->addMembership($otherBusiness, $user, self::TEST_ROLE);

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 6,
            'idempotency_key' => 'modal-open-forge',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 1,
                'reason' => 'Forged business',
                'idempotency_key' => 'modal-forge-biz',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
                'business_id' => $otherBusiness->id,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(0, StockMovement::query()->where('business_id', $otherBusiness->id)->count());
    }

    public function test_modal_rejects_forged_product_variant_and_stock_quantity_fields(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        [, , $otherVariant] = $this->variantFixture('Shop C', 'shop-c-modal');

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 3,
            'idempotency_key' => 'modal-open-forge-fields',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 1,
                'reason' => 'Forged ownership fields',
                'idempotency_key' => 'modal-forge-fields',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
                'product_variant_id' => $otherVariant->id,
                'stock_quantity' => 999,
                'resulting_quantity' => 999,
            ])
            ->assertRedirect(route('inventory.index'))
            ->assertSessionHasErrors(['product_variant_id', 'stock_quantity', 'resulting_quantity']);

        $this->assertSame(3, $variant->fresh()->stock_quantity);
        $this->assertSame(0, $otherVariant->fresh()->stock_quantity);
    }

    public function test_modal_idempotent_replay_does_not_duplicate_stock_change(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 10,
            'idempotency_key' => 'modal-open-idem',
        ]);

        $payload = [
            'movement_type' => 'adjustment',
            'quantity_delta' => 4,
            'reason' => 'Idempotent correction',
            'idempotency_key' => 'modal-adj-idem',
            'ui_context' => 'modal',
            'ui_variant_id' => $variant->id,
        ];

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), $payload)
            ->assertRedirect(route('inventory.index'));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.index'))
            ->post(route('inventory.movements.store', $variant), $payload)
            ->assertRedirect(route('inventory.index'));

        $this->assertSame(14, $variant->fresh()->stock_quantity);
        $this->assertSame(2, StockMovement::query()->count());
        $this->assertSame(
            1,
            StockMovement::query()->where('idempotency_key', 'modal-adj-idem')->count(),
        );
    }

    public function test_guest_cannot_use_modal_adjustment(): void
    {
        [, , $variant] = $this->variantFixture();

        $this->post(route('inventory.movements.store', $variant), [
            'movement_type' => 'adjustment',
            'quantity_delta' => 1,
            'reason' => 'Guest attempt',
            'idempotency_key' => 'modal-guest',
            'ui_context' => 'modal',
            'ui_variant_id' => $variant->id,
        ])->assertRedirect(route('sign-in'));

        $this->assertSame(0, $variant->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_user_without_business_context_cannot_modal_adjust(): void
    {
        $user = User::factory()->create();
        [, , $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 1,
                'reason' => 'No context',
                'idempotency_key' => 'modal-no-ctx',
                'ui_context' => 'modal',
                'ui_variant_id' => $variant->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, $variant->fresh()->stock_quantity);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function variantFixture(string $name = 'Shop A', string $slug = 'shop-a'): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'HP-'.$slug,
            'name' => $name.' Product',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'HV-'.$slug,
            'name' => 'Default',
            'price' => '50.00',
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

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
