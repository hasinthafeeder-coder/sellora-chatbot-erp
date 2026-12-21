<?php

namespace Tests\Feature\Dashboard;

use App\Domain\Analytics\Services\TenantWorkspaceDashboardService;
use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationEvent;
use App\Domain\Conversations\Models\Message;
use App\Domain\Expenses\Services\ExpenseService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_authenticated_tenant_member_can_view_workspace_dashboard(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Dashboard', false)
            ->assertSee($business->name, false)
            ->assertSee('AI messaging activity', false)
            ->assertSee('AI credit balance', false)
            ->assertSee('AI usage allowance', false)
            ->assertSee('Draft orders', false)
            ->assertSee('Proposed orders', false)
            ->assertSee('Recorded expenses', false)
            ->assertSee('Unavailable metrics', false)
            ->assertSee('Unavailable', false)
            ->assertDontSee("Today's Sales", false)
            ->assertDontSee('Gross Profit', false);
    }

    public function test_business_a_cannot_see_business_b_metrics(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a', '100.00');
        [, $businessB, $variantB] = $this->memberWithVariant('Shop B', 'shop-b', '200.00');

        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedConversationBundle($businessA, $now->subDay(), [
            'customer' => 1,
            'assistant_success' => 1,
            'handover' => true,
        ]);
        $this->seedConversationBundle($businessB, $now->subDay(), [
            'customer' => 9,
            'assistant_success' => 7,
            'handover' => true,
        ]);

        app(OrderService::class)->createDraft($businessA, [
            'items' => [['product_variant_id' => $variantA->id, 'quantity' => 1]],
            'idempotency_key' => 'dash-draft-a',
        ]);
        app(OrderService::class)->createDraft($businessB, [
            'items' => [['product_variant_id' => $variantB->id, 'quantity' => 1]],
            'idempotency_key' => 'dash-draft-b',
        ]);

        app(ExpenseService::class)->create($businessA, [
            'description' => 'Rent A',
            'amount' => '1000.00',
            'occurred_on' => $now->toDateString(),
        ]);
        app(ExpenseService::class)->create($businessB, [
            'description' => 'Rent B',
            'amount' => '9999.00',
            'occurred_on' => $now->toDateString(),
        ]);

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $businessA,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['ai']['inbound_messages']);
        $this->assertSame(1, $dashboard['ai']['successful_ai_replies']);
        $this->assertSame(1, $dashboard['ai']['human_handovers']);
        $this->assertSame(1, $dashboard['orders']['draft_created']);
        $this->assertSame(0, $dashboard['orders']['proposed_created']);
        $this->assertSame('1000.00', $dashboard['expenses']['total_amount']);
        $this->assertSame(1, $dashboard['expenses']['active_count']);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('dashboard', ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS]))
            ->assertOk()
            ->assertSee($businessA->name, false)
            ->assertDontSee($businessB->name, false)
            ->assertDontSee('9999.00', false)
            ->assertDontSee('Rent B', false);
    }

    public function test_empty_datasets_do_not_fabricate_sales_or_profit_metrics(): void
    {
        [$user, $business] = $this->memberWithBusiness('Empty Shop', 'empty-shop');

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
        );

        $this->assertSame(0, $dashboard['ai']['inbound_messages']);
        $this->assertSame(0, $dashboard['ai']['successful_ai_replies']);
        $this->assertSame(0, $dashboard['orders']['draft_created']);
        $this->assertSame(0, $dashboard['orders']['proposed_created']);
        $this->assertTrue($dashboard['expenses']['empty']);
        $this->assertSame('0.00', $dashboard['expenses']['total_amount']);
        // Phase E: sales lifecycle KPIs are real queries; empty tenant => real zeros, flagged empty.
        $this->assertTrue($dashboard['sales']['available']);
        $this->assertTrue($dashboard['sales']['empty']);
        $this->assertSame(0, $dashboard['sales']['completed_count']);
        $this->assertFalse($dashboard['profit']['available']);
        $this->assertArrayNotHasKey('count', $dashboard['profit']);
        $this->assertFalse($dashboard['low_stock']['available']);
        $this->assertStringContainsString('COGS', $dashboard['profit']['reason']);
        $this->assertStringContainsString('reorder', strtolower($dashboard['low_stock']['reason']));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No expenses in period', false)
            ->assertSee('Unavailable', false)
            ->assertSee('Completed sales', false)
            ->assertSee('None completed in period', false)
            ->assertSee('No confirmed orders to fulfil', false)
            ->assertDontSee('Gross Profit', false)
            ->assertDontSee('Profit: 0', false);
    }

    public function test_draft_and_proposed_orders_are_not_labelled_confirmed_or_fulfilled(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Order Shop', 'order-shop', '150.00');

        app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'idempotency_key' => 'dash-draft-label',
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling->value,
        ]);

        app(OrderService::class)->createProposed($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => 'Kasun',
            'conversation_id' => $conversation->id,
            'idempotency_key' => 'dash-proposed-label',
        ], ['user' => $user]);

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
        );

        $this->assertSame(1, $dashboard['orders']['draft_created']);
        $this->assertSame(1, $dashboard['orders']['proposed_created']);
        $this->assertSame(OrderStatus::Draft->staffReviewLabel(), $dashboard['orders']['draft_label']);
        $this->assertSame(OrderStatus::Proposed->staffReviewLabel(), $dashboard['orders']['proposed_label']);
        $this->assertSame(0, $dashboard['lifecycle']['confirmed_orders']['count']);
        $this->assertSame(0, $dashboard['sales']['completed_count']);
        $this->assertSame(1, $dashboard['lifecycle']['pending_proposals']['count']);
        $this->assertStringNotContainsString('confirmed', strtolower($dashboard['orders']['draft_label']));
        $this->assertStringNotContainsString('fulfilled', strtolower($dashboard['orders']['proposed_label']));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Draft orders', false)
            ->assertSee('Proposed orders', false)
            ->assertSee('Pending Staff Review', false)
            ->assertSee('not confirmed', false)
            ->assertSee('None confirmed in period', false)
            ->assertDontSee('Fulfilled orders', false);
    }

    public function test_billing_values_are_labelled_as_estimates(): void
    {
        [$user, $business] = $this->memberWithBusiness('Billing Shop', 'billing-shop');
        $this->createAssignedPlan($business, included: 10, rate: '2.50');

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Estimated extra usage', false)
            ->assertSee('Estimate only', false)
            ->assertSee('Included allowance', false)
            ->assertSee('Remaining allowance', false);

        $html = $response->getContent();
        $this->assertStringContainsString('estimate', strtolower($html));
        $this->assertStringNotContainsString('Invoice paid', $html);
    }

    public function test_date_range_filtering_scopes_period_metrics(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Range Shop', 'range-shop', '80.00');
        $now = CarbonImmutable::parse('2026-11-20 12:00:00', 'Asia/Colombo');

        $this->seedConversationBundle($business, $now->subDays(2), [
            'customer' => 2,
            'assistant_success' => 1,
            'handover' => true,
        ]);
        $this->seedConversationBundle($business, $now->subDays(20), [
            'customer' => 5,
            'assistant_success' => 4,
            'handover' => true,
        ]);

        $recentOrder = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'idempotency_key' => 'range-draft-recent',
        ]);
        $oldOrder = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'idempotency_key' => 'range-draft-old',
        ]);
        $this->forceTimestamp($recentOrder, $now->subDay());
        $this->forceTimestamp($oldOrder, $now->subDays(20));

        app(ExpenseService::class)->create($business, [
            'description' => 'Recent expense',
            'amount' => '250.00',
            'occurred_on' => $now->subDay()->toDateString(),
        ]);
        app(ExpenseService::class)->create($business, [
            'description' => 'Old expense',
            'amount' => '900.00',
            'occurred_on' => $now->subDays(20)->toDateString(),
        ]);

        $today = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_TODAY],
            $now,
        );
        $week = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );
        $month = app(TenantWorkspaceDashboardService::class)->forBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_30_DAYS],
            $now,
        );

        $this->assertSame(0, $today['ai']['inbound_messages']);
        $this->assertSame(0, $today['orders']['draft_created']);
        $this->assertTrue($today['expenses']['empty']);

        $this->assertSame(2, $week['ai']['inbound_messages']);
        $this->assertSame(1, $week['ai']['successful_ai_replies']);
        $this->assertSame(1, $week['ai']['human_handovers']);
        $this->assertSame(1, $week['orders']['draft_created']);
        $this->assertSame('250.00', $week['expenses']['total_amount']);

        $this->assertSame(7, $month['ai']['inbound_messages']);
        $this->assertSame(5, $month['ai']['successful_ai_replies']);
        $this->assertSame(2, $month['ai']['human_handovers']);
        $this->assertSame(2, $month['orders']['draft_created']);
        $this->assertSame('1150.00', $month['expenses']['total_amount']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard', ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS]))
            ->assertOk()
            ->assertSee('Showing period:', false)
            ->assertSee('Last 7 days', false);
    }

    public function test_low_stock_remains_unavailable_without_inventory_threshold_rules(): void
    {
        [$user, $business] = $this->memberWithBusiness('Stock Shop', 'stock-shop');

        $dashboard = app(TenantWorkspaceDashboardService::class)->forBusiness($business);

        $this->assertFalse($dashboard['low_stock']['available']);
        $this->assertArrayNotHasKey('count', $dashboard['low_stock']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Low stock', false)
            ->assertSee('No reorder threshold rule', false);
    }

    public function test_guest_is_redirected_from_dashboard(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('sign-in'));
    }

    /**
     * @param  array{
     *     customer?: int,
     *     assistant_success?: int,
     *     human?: int,
     *     handover?: bool,
     *     needs_human?: bool
     * }  $opts
     */
    private function seedConversationBundle(Business $business, CarbonImmutable $at, array $opts): Conversation
    {
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ! empty($opts['needs_human'])
                ? ConversationStatus::NeedsHuman->value
                : ConversationStatus::AiHandling->value,
            'needs_human' => ! empty($opts['needs_human']),
        ]);
        $this->forceTimestamp($conversation, $at);

        for ($i = 0; $i < (int) ($opts['customer'] ?? 0); $i++) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'role' => 'customer',
                'visibility' => MessageVisibility::Customer,
                'content' => "Customer {$i}",
            ]);
            $this->forceTimestamp($message, $at);
        }

        for ($i = 0; $i < (int) ($opts['assistant_success'] ?? 0); $i++) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'role' => 'assistant',
                'visibility' => MessageVisibility::Customer,
                'content' => "Assistant {$i}",
                'metadata' => ['outcome' => 'success', 'provider' => 'test'],
            ]);
            $this->forceTimestamp($message, $at);
        }

        for ($i = 0; $i < (int) ($opts['human'] ?? 0); $i++) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'role' => 'human',
                'visibility' => MessageVisibility::Customer,
                'content' => "Human {$i}",
            ]);
            $this->forceTimestamp($message, $at);
        }

        if (! empty($opts['handover'])) {
            $event = ConversationEvent::query()->create([
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'event_type' => ConversationEventType::HandoverRequested->value,
            ]);
            ConversationEvent::query()->whereKey($event->id)->update([
                'created_at' => $at->utc(),
            ]);
        }

        return $conversation;
    }

    private function forceTimestamp(Model $model, CarbonImmutable $at): void
    {
        $model->newQuery()->whereKey($model->getKey())->update([
            'created_at' => $at->utc(),
            'updated_at' => $at->utc(),
        ]);
        $model->refresh();
    }

    private function createAssignedPlan(Business $business, int $included, string $rate): void
    {
        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'code' => 'dash_plan_'.$business->slug.'_'.uniqid(),
            'name' => 'Dashboard Plan '.$business->name,
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => $included,
            'extra_unit_rate' => $rate,
            'currency' => 'LKR',
        ]);
        $plans->assignPlanToBusiness($business, $plan);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(string $name, string $slug, string $price): array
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
