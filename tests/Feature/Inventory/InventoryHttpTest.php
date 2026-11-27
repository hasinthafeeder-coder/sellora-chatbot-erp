<?php

namespace Tests\Feature\Inventory;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryHttpTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_member_can_view_stock_and_record_receipt(): void
    {
        [$user, $business, $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('Inventory', false)
            ->assertSee($variant->sku, false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'receipt',
                'quantity' => 6,
                'reason' => 'Received delivery',
                'idempotency_key' => 'http-recv-1',
            ])
            ->assertRedirect(route('inventory.show', $variant));

        $this->assertSame(6, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_adjustment_requires_reason_via_http(): void
    {
        [$user, $business, $variant] = $this->variantFixture();
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 4,
            'idempotency_key' => 'http-open',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.show', $variant))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'adjustment',
                'quantity_delta' => 1,
                'idempotency_key' => 'http-adj-missing-reason',
            ])
            ->assertRedirect(route('inventory.show', $variant))
            ->assertSessionHasErrors('reason');

        $this->assertSame(4, $variant->fresh()->stock_quantity);
    }

    public function test_cannot_mutate_another_business_variant(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, , $variantB] = $this->variantFixture('Shop B', 'shop-b');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('inventory.movements.store', $variantB), [
                'movement_type' => 'receipt',
                'quantity' => 1,
                'idempotency_key' => 'http-cross',
            ])
            ->assertForbidden();

        $this->assertSame(0, $variantB->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_resulting_quantity_from_client_is_prohibited(): void
    {
        [$user, $business, $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'receipt',
                'quantity' => 2,
                'resulting_quantity' => 999,
                'idempotency_key' => 'http-result-prohibited',
            ])
            ->assertSessionHasErrors('resulting_quantity');

        $this->assertSame(0, $variant->fresh()->stock_quantity);
    }

    public function test_http_rejects_idempotent_replay_with_different_quantity(): void
    {
        [$user, $business, $variant] = $this->variantFixture();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'receipt',
                'quantity' => 5,
                'idempotency_key' => 'http-idem-qty',
            ])
            ->assertRedirect(route('inventory.show', $variant));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('inventory.show', $variant))
            ->post(route('inventory.movements.store', $variant), [
                'movement_type' => 'receipt',
                'quantity' => 9,
                'idempotency_key' => 'http-idem-qty',
            ])
            ->assertRedirect(route('inventory.show', $variant))
            ->assertSessionHasErrors('quantity');

        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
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
