<?php

namespace Tests\Feature\Attribution;

use App\Domain\Attribution\Models\MetaAdInsightDay;
use App\Domain\Attribution\Services\ConversationAttributionService;
use App\Domain\Attribution\Services\MetaAdsSpendSyncService;
use App\Domain\Attribution\Services\MetaMarketingConnectionService;
use App\Domain\Attribution\Services\RoasReportingService;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetaAdsRoasTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_spend_does_not_become_zero_and_roas_stays_unavailable(): void
    {
        $business = app(BusinessService::class)->create(['name' => 'ROAS Shop', 'slug' => 'roas-shop']);

        $report = app(RoasReportingService::class)->report($business);

        $this->assertFalse($report['spend']['available']);
        $this->assertNull($report['spend']['spend_total']);
        $this->assertFalse($report['roas']['available']);
        $this->assertNull($report['roas']['value']);
    }

    public function test_sync_persists_spend_and_calculates_roas_from_observed_revenue(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create(['name' => 'ROAS Live', 'slug' => 'roas-live']);
        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        app(MetaMarketingConnectionService::class)->connect($business, [
            'access_token' => 'EAAG_test',
            'ad_account_id' => 'act_999',
            'ad_account_name' => 'Test Account',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_999/campaigns*' => Http::response(['data' => [
                ['id' => 'camp1', 'name' => 'Camp', 'status' => 'ACTIVE'],
            ]], 200),
            'https://graph.facebook.com/v21.0/act_999/adsets*' => Http::response(['data' => []], 200),
            'https://graph.facebook.com/v21.0/act_999/ads*' => Http::response(['data' => [
                ['id' => '1234567890', 'name' => 'Ad', 'status' => 'ACTIVE', 'adset_id' => 'as1', 'campaign_id' => 'camp1'],
            ]], 200),
            'https://graph.facebook.com/v21.0/act_999/insights*' => Http::response(['data' => [
                [
                    'ad_id' => '1234567890',
                    'campaign_id' => 'camp1',
                    'adset_id' => 'as1',
                    'spend' => '100.00',
                    'impressions' => 10,
                    'clicks' => 2,
                    'date_start' => now('Asia/Colombo')->toDateString(),
                    'date_stop' => now('Asia/Colombo')->toDateString(),
                ],
            ]], 200),
        ]);

        $sync = app(MetaAdsSpendSyncService::class)->syncBusiness($business);
        $this->assertNull($sync['error']);
        $this->assertGreaterThan(0, $sync['insight_days']);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'whatsapp_business',
            'external_id' => '94770001111',
            'status' => ConversationStatus::AiHandling->value,
        ]);

        app(ConversationAttributionService::class)->captureWhatsAppReferral($conversation, [
            'source_type' => 'ad',
            'source_id' => '1234567890',
            'ctwa_clid' => 'clid-1',
        ]);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'ROAS-P',
            'name' => 'ROAS Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'ROAS-V',
            'name' => 'Default',
            'price' => '500.00',
            'stock_quantity' => 0,
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => 'roas-open',
        ]);

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'conversation_id' => $conversation->id,
            'customer_name' => 'Buyer',
            'delivery_fee_amount' => '0.00',
            'user' => $user,
            'idempotency_key' => 'roas-order',
        ]);
        app(OrderService::class)->confirm($business, $order, $user);

        $report = app(RoasReportingService::class)->report($business, [
            'from' => now('Asia/Colombo')->toDateString(),
            'to' => now('Asia/Colombo')->toDateString(),
        ]);

        $this->assertTrue($report['spend']['available']);
        $this->assertSame('100.00', $report['spend']['spend_total']);
        $this->assertSame('500.00', $report['attribution']['observed_revenue_total']);
        $this->assertTrue($report['roas']['available']);
        $this->assertSame('5.0000', $report['roas']['value']);

        $this->assertSame(1, MetaAdInsightDay::query()->where('business_id', $business->id)->count());
    }
}
