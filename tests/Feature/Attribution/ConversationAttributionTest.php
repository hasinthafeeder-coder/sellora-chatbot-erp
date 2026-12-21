<?php

namespace Tests\Feature\Attribution;

use App\Domain\Attribution\Models\OrderAttribution;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationAttributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_referral_is_captured_and_linked_to_order(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => 'Ads Shop',
            'slug' => 'ads-shop',
        ]);
        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'whatsapp',
            'external_id' => '94772222222',
            'status' => ConversationStatus::AiHandling->value,
        ]);

        $service = app(ConversationAttributionService::class);
        $attribution = $service->captureWhatsAppReferral($conversation, [
            'source_type' => 'ad',
            'source_id' => '1234567890',
            'ctwa_clid' => 'clid-abc',
            'headline' => 'Summer sale',
        ]);

        $this->assertNotNull($attribution);
        $this->assertSame('observed', $attribution->observation_quality);

        // First-touch: second capture does not overwrite.
        $again = $service->captureWhatsAppReferral($conversation, [
            'source_type' => 'ad',
            'source_id' => '999',
            'ctwa_clid' => 'other',
        ]);
        $this->assertSame($attribution->id, $again?->id);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'ADS-P',
            'name' => 'Attributed Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'ADS-V',
            'name' => 'Default',
            'price' => '250.00',
            'stock_quantity' => 0,
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'attr-open-1',
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'conversation_id' => $conversation->id,
            'customer_name' => 'Ad Customer',
            'delivery_fee_amount' => '0.00',
            'user' => $user,
            'idempotency_key' => 'attr-order-1',
        ]);

        $link = OrderAttribution::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($link);
        $this->assertSame($attribution->id, $link->conversation_attribution_id);
        $this->assertSame('observed', $link->link_quality);

        $confirmed = app(OrderService::class)->confirm($business, $order, $user);
        $this->assertSame(OrderStatus::Confirmed, $confirmed->status);

        $metrics = $service->revenueBySource($business);
        $this->assertSame('250.00', $metrics['observed_revenue_total']);
        $this->assertFalse($metrics['ad_spend']['available']);
    }
}
