<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderStaffReviewUiTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_proposed_orders_display_as_pending_staff_review_on_list_and_show(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Review Shop', 'review-shop', '150.00');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 2],
            ],
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'customer_phone_secondary' => '0719876543',
            'delivery_address' => '12 Galle Road, Colombo',
            'postal_code' => '00300',
            'payment_method' => 'COD',
            'conversation_id' => $conversation->id,
            'idempotency_key' => 'staff-review-ui-1',
        ], ['user' => $user]);

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('Pending Staff Review', $order->status->staffReviewLabel());
        $this->assertTrue($order->status->isPendingStaffReview());
        $this->assertTrue($order->isChatbotProposal());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Pending Staff Review', false)
            ->assertSee('Chatbot proposal', false)
            ->assertSee('Nimal Perera', false)
            ->assertSee('Staff review guidance', false)
            ->assertSee('Stored as proposed', false);

        $show = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Pending Staff Review', false)
            ->assertSee('Nimal Perera', false)
            ->assertSee('0771234567', false)
            ->assertSee('0719876543', false)
            ->assertSee('12 Galle Road, Colombo', false)
            ->assertSee('00300', false)
            ->assertSee('Confirm sale', false)
            ->assertSee('Not determined', false)
            ->assertSee('Stored status: proposed', false);

        $html = $show->getContent();
        $confirmUrl = preg_quote(route('orders.confirm', $order), '/');
        $this->assertMatchesRegularExpression(
            '/<form[^>]*method="post"[^>]*action="'.$confirmUrl.'"[^>]*>/i',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/<button[^>]*type="submit"[^>]*>\s*Confirm sale\s*<\/button>/s',
            $html,
        );
        // Avoid matching Tailwind "disabled:*" utility classes on the enabled button.
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*\sdisabled(?:\s|=|>)[^>]*>\s*Confirm sale\s*<\/button>/s',
            $html,
        );
        $this->assertStringNotContainsString('Disabled — Task 32 blocked', $html);
        $this->assertStringNotContainsString('confirmed_at', $html);
        $this->assertSame(OrderStatus::Proposed, $order->fresh()->status);
    }

    public function test_reviewing_proposed_order_does_not_change_stock_or_status(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Stock Safe', 'stock-safe', '100.00');

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 7,
            'idempotency_key' => 'review-stock-open',
        ]);

        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 3],
            ],
            'customer_name' => 'Kamal',
            'customer_phone' => '0771111111',
            'customer_phone_secondary' => '0712222222',
            'delivery_address' => 'Kandy',
            'postal_code' => '20000',
            'idempotency_key' => 'review-no-stock',
        ], ['user' => $user]);

        $movementsBefore = StockMovement::query()->count();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Pending Staff Review', false);

        $this->assertSame(7, $variant->fresh()->stock_quantity);
        $this->assertSame($movementsBefore, StockMovement::query()->count());
        $this->assertSame(OrderStatus::Proposed, $order->fresh()->status);
        $this->assertContains('confirmed', OrderStatus::values());
        $this->assertTrue(method_exists(app(OrderService::class), 'confirm'));
    }

    public function test_tenant_a_cannot_access_tenant_b_proposed_orders(): void
    {
        [$userA, $businessA, $variantA] = $this->memberWithVariant('Shop A', 'shop-a-review', '80.00');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-review');

        $order = app(OrderService::class)->createProposed($businessA, [
            'items' => [
                ['product_variant_id' => $variantA->id, 'quantity' => 1],
            ],
            'customer_name' => 'Secret Customer',
            'idempotency_key' => 'iso-proposed-a',
        ], ['user' => $userA]);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('orders.index'))
            ->assertOk()
            ->assertDontSee('Secret Customer', false)
            ->assertDontSee('#'.$order->id, false);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('orders.show', $order))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Pending Staff Review', false);
    }

    public function test_guests_and_users_without_business_context_cannot_access_orders(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Auth Shop', 'auth-shop', '50.00');
        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'idempotency_key' => 'auth-proposed',
        ], ['user' => $user]);

        $this->get(route('orders.index'))->assertRedirect(route('sign-in'));
        $this->get(route('orders.show', $order))->assertRedirect(route('sign-in'));

        $outsider = User::factory()->create();

        $this->actingAs($outsider)
            ->get(route('orders.index'))
            ->assertForbidden();

        $this->actingAs($outsider)
            ->get(route('orders.show', $order))
            ->assertForbidden();
    }

    public function test_draft_orders_are_not_labeled_pending_staff_review(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Draft Shop', 'draft-shop', '40.00');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'customer_name' => 'Draft Customer',
            'idempotency_key' => 'draft-label',
            'user' => $user,
        ]);

        $this->assertSame('Draft', $order->status->staffReviewLabel());
        $this->assertFalse($order->status->isPendingStaffReview());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Draft', false)
            ->assertSee('Draft ready for confirmation', false)
            ->assertDontSee('Pending Staff Review', false)
            ->assertSee('Confirm sale', false);
    }

    public function test_presentation_delivery_fee_uses_fixed_precision_when_present_on_payload(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Fee Shop', 'fee-shop', '100.00');

        $order = app(OrderService::class)->createProposed($business, [
            'items' => [
                ['product_variant_id' => $variant->id, 'quantity' => 1],
            ],
            'idempotency_key' => 'fee-present',
        ], ['user' => $user]);

        $order->forceFill([
            'proposal_payload' => array_merge($order->proposal_payload ?? [], [
                'delivery_fee_amount' => '250.5',
            ]),
        ])->save();

        $this->assertSame('250.50', $order->fresh()->presentationDeliveryFee());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('orders.show', $order->fresh()))
            ->assertOk()
            ->assertSee('250.50', false)
            ->assertSee('Pending Staff Review', false);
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
            'name' => 'Review Product',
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
