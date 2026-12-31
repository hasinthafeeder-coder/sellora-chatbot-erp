<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\BusinessKnowledgeGateService;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Chatbot Control Center foundation — access, isolation, empty states, token safety.
 */
class ChatbotControlCenterTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'owner';

    public function test_tenant_member_can_access_chatbot_control_center(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Chatbot Control Center', false)
            ->assertSee('Not Configured', false)
            ->assertSee('WhatsApp Business Platform', false)
            ->assertSee('Facebook Pages / Messenger', false)
            ->assertSee('Instagram messaging', false)
            ->assertSee('Setup not configured', false)
            ->assertSee('No billing plan assigned', false)
            ->assertSee('No accounts connected', false);
    }

    public function test_unauthenticated_users_are_redirected_to_sign_in(): void
    {
        $this->get(route('chatbot.index'))
            ->assertRedirect(route('sign-in'));

        $this->post(route('chatbot.activate'))
            ->assertRedirect(route('sign-in'));
    }

    public function test_missing_package_and_credit_data_does_not_fabricate_values_or_error(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'));

        $response->assertOk()
            ->assertSee('No billing plan assigned', false)
            ->assertSee('No active billing plan is assigned to this business.', false)
            ->assertDontSee('credit_balance', false)
            ->assertDontSee('LKR 0.00 credits', false);
    }

    public function test_conversation_counts_are_scoped_to_active_business(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        Conversation::query()->create([
            'business_id' => $businessA->id,
            'channel' => 'web',
            'status' => 'ai_handling',
            'needs_human' => true,
        ]);
        Conversation::query()->create([
            'business_id' => $businessA->id,
            'channel' => 'web',
            'status' => 'ai_handling',
            'needs_human' => false,
        ]);
        Conversation::query()->create([
            'business_id' => $businessB->id,
            'channel' => 'web',
            'status' => 'ai_handling',
            'needs_human' => true,
        ]);

        $response = $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Conversations', false)
            ->assertSee('Needs attention', false);

        $response->assertSee('2', false);
        $response->assertSee('1', false);
        $this->assertSame(2, Conversation::query()->where('business_id', $businessA->id)->count());
        $this->assertSame(1, Conversation::query()
            ->where('business_id', $businessA->id)
            ->where('needs_human', true)
            ->count());
    }

    public function test_member_can_activate_and_pause_chatbot_status(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->prepareApprovedKnowledge($user, $business);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.activate'))
            ->assertRedirect(route('chatbot.index'));

        $setting = ChatbotSetting::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($setting);
        $this->assertSame(ChatbotStatus::Active, $setting->status);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Active', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.pause'))
            ->assertRedirect(route('chatbot.index'));

        $this->assertSame(ChatbotStatus::Paused, $setting->fresh()->status);
    }

    public function test_control_center_shows_knowledge_gate_before_activation(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Business knowledge gate', false)
            ->assertSee('Incomplete', false)
            ->assertSee('Business knowledge complete and approved', false);
    }

    public function test_unconnected_platforms_are_never_shown_as_successfully_connected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'wa-page-1',
            'display_name' => 'Disconnected WA',
            'status' => PlatformConnectionStatus::Disconnected,
            'credentials' => 'secret-token-should-not-render',
            'last_checked_at' => null,
        ]);

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'));

        $response->assertOk()
            ->assertSee('Disconnected WA', false)
            ->assertSee('Disconnected', false)
            ->assertDontSee('secret-token-should-not-render', false);

        $this->assertFalse(
            PlatformConnection::query()
                ->where('business_id', $business->id)
                ->get()
                ->contains(fn (PlatformConnection $connection) => $connection->isSuccessfullyConnected())
        );

        // Avoid substring false-positives from the word "Disconnected".
        $this->assertDoesNotMatchRegularExpression(
            '/>\s*Connected\s*</',
            $response->getContent()
        );
    }

    public function test_successful_connection_badge_only_when_status_is_connected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::Instagram,
            'external_account_id' => 'ig-1',
            'display_name' => 'Live IG',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'live-secret-token',
            'last_checked_at' => now(),
            'webhook_subscribed' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Live IG', false)
            // Adapters exist; without inbound/outbound evidence this stays awaiting activity — not fake Operational.
            ->assertSee('Connected — awaiting activity', false)
            ->assertDontSee('live-secret-token', false);
    }

    public function test_whatsapp_connection_without_activity_is_not_shown_as_operational(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'wa-unverified',
            'display_name' => 'Unverified WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'wa-secret',
            'last_checked_at' => now(),
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'));

        $response->assertOk()
            ->assertSee('Unverified WA', false)
            ->assertSee('Connected — awaiting activity', false)
            ->assertSee('Setup checklist', false)
            ->assertSee('Last inbound:', false)
            ->assertSee('Unavailable', false)
            ->assertDontSee('wa-secret', false);

        $this->assertDoesNotMatchRegularExpression(
            '/>\s*Operational\s*</',
            $response->getContent()
        );
    }

    public function test_whatsapp_connection_with_inbound_evidence_is_operational(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'wa-live',
            'display_name' => 'Live WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'wa-live-secret',
            'last_checked_at' => now(),
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);

        Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'status' => 'ai_handling',
            'platform_connection_id' => $connection->id,
            'last_customer_inbound_at' => now()->subMinute(),
            'external_id' => 'customer-1',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Live WA', false)
            ->assertSee('Operational', false)
            ->assertDontSee('wa-live-secret', false);
    }

    public function test_tenant_cannot_view_or_disconnect_another_tenants_platform_connection(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $foreign = app(PlatformConnectionService::class)->recordConnection($businessB, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'fb-foreign',
            'display_name' => 'Foreign Page',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'foreign-secret',
            'last_checked_at' => now(),
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertDontSee('Foreign Page', false)
            ->assertDontSee('foreign-secret', false)
            ->assertDontSee('fb-foreign', false);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.connections.disconnect', $foreign))
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $foreign->status);
        $this->assertNotNull($foreign->credentials);
        $this->assertNull($foreign->disconnected_at);
    }

    public function test_authorized_member_can_disconnect_own_connection_and_clears_credentials(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'wa-own',
            'display_name' => 'Own WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'own-secret-token',
            'last_checked_at' => now(),
            'webhook_subscribed' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.disconnect', $connection), [
                'confirm_disconnect' => '1',
            ])
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'));

        $connection->refresh();
        $this->assertSame(PlatformConnectionStatus::Disconnected, $connection->status);
        $this->assertNull($connection->credentials);
        $this->assertFalse($connection->webhook_subscribed);
        $this->assertFalse($connection->outbound_enabled);
        $this->assertNotNull($connection->disconnected_at);

        $raw = DB::table('platform_connections')->where('id', $connection->id)->first();
        $this->assertNotNull($raw);
        $this->assertNull($raw->credentials);
    }

    public function test_sensitive_tokens_are_hidden_from_model_serialization(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'wa-serial',
            'display_name' => 'Serial WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => 'never-serialize-me',
        ]);

        $array = $connection->toArray();
        $json = $connection->toJson();

        $this->assertArrayNotHasKey('credentials', $array);
        $this->assertStringNotContainsString('never-serialize-me', $json);
        $this->assertSame(['access_token' => 'never-serialize-me'], $connection->credentials);

        $raw = DB::table('platform_connections')->where('id', $connection->id)->value('credentials');
        $this->assertNotSame('never-serialize-me', $raw);
        $this->assertStringContainsString('never-serialize-me', Crypt::decryptString($raw));
    }

    public function test_platform_setup_page_shows_honest_not_configured_state(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertOk()
            ->assertSee('WhatsApp Business Platform', false)
            ->assertSee('Manual WhatsApp Cloud API connection', false)
            ->assertDontSee('Authorize with Meta', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertOk()
            ->assertSee('Setup required', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'not_a_platform'))
            ->assertNotFound();
    }

    public function test_user_without_membership_cannot_access_chatbot_control_center(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Orphan Shop', 'orphan-shop');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertForbidden();
    }

    public function test_migrations_create_expected_postgresql_compatible_schema(): void
    {
        $this->assertTrue(Schema::hasTable('chatbot_settings'));
        $this->assertTrue(Schema::hasTable('platform_connections'));
        $this->assertTrue(Schema::hasColumns('chatbot_settings', [
            'id', 'business_id', 'status', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('platform_connections', [
            'id',
            'business_id',
            'platform',
            'external_account_id',
            'display_name',
            'status',
            'credentials',
            'token_expires_at',
            'webhook_subscribed',
            'outbound_enabled',
            'provider_metadata',
            'last_checked_at',
            'disconnected_at',
            'created_at',
            'updated_at',
        ]));
        $this->assertTrue(Schema::hasTable('platform_oauth_states'));
        $this->assertTrue(Schema::hasTable('platform_webhook_events'));
        $this->assertTrue(Schema::hasTable('billing_plans'));
        $this->assertTrue(Schema::hasTable('ai_usage_ledger_entries'));
        $this->assertTrue(Schema::hasTable('ai_usage_billing_period_summaries'));

        $connection = PlatformConnection::query()->create([
            'business_id' => $this->makeBusiness('Schema Shop', 'schema-shop')->id,
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'schema-fb',
            'display_name' => 'Schema Page',
            'status' => PlatformConnectionStatus::Error,
            'credentials' => null,
            'webhook_subscribed' => false,
        ]);

        $this->assertDatabaseHas('platform_connections', [
            'id' => $connection->id,
            'external_account_id' => 'schema-fb',
            'status' => PlatformConnectionStatus::Error->value,
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness($name, $slug);
        $this->attach($user, $business);

        return [$user, $business];
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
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

    private function prepareApprovedKnowledge(User $user, Business $business): void
    {
        app(BusinessKnowledgeService::class)->upsert($business, [
            'description' => 'We sell linen fashion across Colombo.',
            'opening_hours' => 'Mon-Sat 10:00-18:00',
            'delivery_areas' => 'Colombo and suburbs',
            'delivery_fees_rules' => 'Flat fee inside Colombo',
            'delivery_fee_amount' => '350.00',
            'cod_available' => '1',
            'return_exchange_policy' => '7-day exchange for unused items',
            'assistant_instructions' => 'Reply in English or Sinhala. Collect name and phone for orders. Escalate disputes to a human.',
        ]);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'CC-SKU-1',
            'name' => 'Control Center Product',
            'description' => 'Priced active product',
            'is_active' => true,
        ]);

        ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'CC-SKU-1-V1',
            'name' => 'Default',
            'attributes' => ['colour' => 'blue', 'size' => 'M'],
            'price' => '1500.00',
            'cost_price' => '50.00',
            'is_available' => true,
        ]);

        app(BusinessKnowledgeGateService::class)->approve($business, $user);
    }
}
