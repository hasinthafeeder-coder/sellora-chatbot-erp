<?php

namespace Tests\Feature\Dashboard;

use App\Domain\Analytics\Services\TenantWorkspaceDashboardService;
use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 32 Phase E (Decision 11) — progressive lifecycle KPIs.
 */
class TenantDashboardLifecycleKpiTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_lifecycle_kpis_have_correct_counts(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('KPI Shop', 'kpi-shop');
        $this->seedStock($business, $variant, 100, 'kpi-open');

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling->value,
        ]);
        app(OrderService::class)->createProposed($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => 'Kasun',
            'conversation_id' => $conversation->id,
            'idempotency_key' => 'kpi-proposed',
        ], ['user' => $user]);
        // A staff draft is neither a pending chatbot proposal nor confirmed.
        $this->draft($business, $user, $variant, 1, 'kpi-draft');

        $none = $this->confirmed($business, $user, $variant, 2, 'kpi-none');
        $partial = $this->confirmed($business, $user, $variant, 4, 'kpi-partial');
        $this->fulfil($business, $partial, $user, 1, 'kpi-partial-b');
        $done = $this->confirmed($business, $user, $variant, 3, 'kpi-done');
        $this->fulfil($business, $done, $user, 3, 'kpi-done-b');

        Order::query()->whereKey($done->id)->update(['payment_status' => 'paid']);
        Order::query()->whereKey($partial->id)->update(['payment_status' => 'under_review']);
        // $none stays unpaid (default).

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
        );

        $this->assertSame(1, $dashboard['lifecycle']['pending_proposals']['count']);
        $this->assertSame(3, $dashboard['lifecycle']['confirmed_orders']['count']);
        $this->assertSame(3, $dashboard['lifecycle']['fulfilment']['total_confirmed']);
        $this->assertSame(1, $dashboard['lifecycle']['fulfilment']['not_fulfilled']);
        $this->assertSame(1, $dashboard['lifecycle']['fulfilment']['partial']);
        $this->assertSame(1, $dashboard['lifecycle']['fulfilment']['completed']);
        $this->assertSame(1, $dashboard['lifecycle']['payments']['unpaid']);
        $this->assertSame(1, $dashboard['lifecycle']['payments']['under_review']);
        $this->assertSame(2, $dashboard['lifecycle']['payments']['pending_total']);
        $this->assertTrue($dashboard['sales']['available']);
        $this->assertSame(1, $dashboard['sales']['completed_count']);
        $this->assertFalse($dashboard['profit']['available']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Pending chatbot proposals', false)
            ->assertSee('Confirmed orders', false)
            ->assertSee('Completed sales', false)
            ->assertSee('Pending payments', false)
            ->assertSee('Partially fulfilled', false)
            ->assertSee('Fully fulfilled', false)
            ->assertSee('Profit', false)
            ->assertSee('Profit is unavailable because COGS', false)
            ->assertDontSee('Gross Profit', false)
            ->assertDontSee('Profit: 0', false);
    }

    public function test_confirmed_orders_and_completed_sales_respect_the_period_filter(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Period Shop', 'period-shop');
        $this->seedStock($business, $variant, 100, 'period-open');
        $now = CarbonImmutable::now('Asia/Colombo');

        $old = $this->confirmed($business, $user, $variant, 1, 'period-old');
        $this->fulfil($business, $old, $user, 1, 'period-old-b');
        $recent = $this->confirmed($business, $user, $variant, 1, 'period-recent');
        $this->fulfil($business, $recent, $user, 1, 'period-recent-b');

        Order::query()->whereKey($old->id)->update(['confirmed_at' => $now->subDays(40)->utc()]);

        $week = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $week['lifecycle']['confirmed_orders']['count']);
        $this->assertSame(1, $week['sales']['completed_count']);
        // Fulfilment snapshot is not period-filtered.
        $this->assertSame(2, $week['lifecycle']['fulfilment']['completed']);
    }

    public function test_empty_tenant_shows_honest_empty_states_and_hides_profit(): void
    {
        [$user, $business] = $this->memberWithBusiness('Empty KPI Shop', 'empty-kpi');

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness($business);

        $this->assertTrue($dashboard['lifecycle']['pending_proposals']['empty']);
        $this->assertTrue($dashboard['lifecycle']['confirmed_orders']['empty']);
        $this->assertTrue($dashboard['lifecycle']['fulfilment']['empty']);
        $this->assertTrue($dashboard['lifecycle']['payments']['empty']);
        $this->assertTrue($dashboard['sales']['empty']);
        $this->assertFalse($dashboard['profit']['available']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('None awaiting review', false)
            ->assertSee('None confirmed in period', false)
            ->assertSee('None completed in period', false)
            ->assertSee('No unpaid or under-review confirmed orders', false)
            ->assertSee('No confirmed orders to fulfil', false)
            ->assertSee('Profit is unavailable', false)
            ->assertDontSee('Gross Profit', false);
    }

    public function test_lifecycle_kpis_are_tenant_isolated(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'kpi-iso-a');
        [$userB, $businessB, $variantB] = $this->memberWithVariant('Shop B', 'kpi-iso-b');
        $this->seedStock($businessA, $variantA, 10, 'kpi-iso-open-a');
        $this->seedStock($businessB, $variantB, 10, 'kpi-iso-open-b');

        $orderA = $this->confirmed($businessA, $userA, $variantA, 1, 'kpi-iso-a');
        $this->fulfil($businessA, $orderA, $userA, 1, 'kpi-iso-a-b');
        foreach (['b1', 'b2', 'b3'] as $key) {
            $orderB = $this->confirmed($businessB, $userB, $variantB, 1, 'kpi-iso-'.$key);
            $this->fulfil($businessB, $orderB, $userB, 1, 'kpi-iso-'.$key.'-b');
        }

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness($businessA);

        $this->assertSame(1, $dashboard['lifecycle']['confirmed_orders']['count']);
        $this->assertSame(1, $dashboard['sales']['completed_count']);
        $this->assertSame(1, $dashboard['lifecycle']['fulfilment']['total_confirmed']);
    }

    private function draft(Business $business, User $user, ProductVariant $variant, int $qty, string $key): Order
    {
        return app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => $qty]],
            'user' => $user,
            'idempotency_key' => $key,
        ]);
    }

    private function confirmed(Business $business, User $user, ProductVariant $variant, int $qty, string $key): Order
    {
        return app(OrderService::class)
            ->confirm($business, $this->draft($business, $user, $variant, $qty, $key), $user)
            ->load('items');
    }

    private function fulfil(Business $business, Order $order, User $user, int $qty, string $key): void
    {
        $order->loadMissing('items');

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => [['order_item_id' => $order->items->first()->id, 'quantity' => $qty]],
            'idempotency_key' => $key,
        ]);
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
