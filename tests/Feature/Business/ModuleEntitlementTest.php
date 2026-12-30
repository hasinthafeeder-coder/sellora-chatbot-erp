<?php

namespace Tests\Feature\Business;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\Attribution\Jobs\SyncMetaAdsSpend;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Attribution\Services\MetaAdsSpendSyncService;
use App\Domain\Attribution\Services\MetaMarketingConnectionService;
use App\Domain\Billing\Services\AiUsageEligibilityService;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Exceptions\ModuleDisabledException;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Models\BusinessModuleEntitlement;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Enums\FollowUpStatus;
use App\Domain\FollowUps\Models\ConversationFollowUp;
use App\Domain\FollowUps\Services\ConversationFollowUpService;
use App\Domain\FollowUps\Services\FollowUpSettingsService;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Services\FeederCatalogService;
use App\Domain\Integrations\Feeder\Services\FeederConnectionService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use App\Support\Workspace\Navigation;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

/**
 * Stage 2 — tenant module entitlements: admin management, server-side enforcement,
 * tenant isolation, background-job behaviour and independence from billing.
 */
class ModuleEntitlementTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const ROLE = 'member';

    private const ERP_ROUTES = ['inventory.index', 'purchases.index', 'suppliers.index', 'expenses.index', 'reports'];

    private const SHARED_CORE_ROUTES = ['dashboard', 'products.index', 'categories.index', 'orders.index', 'sales', 'customers.index', 'delivery-fees.index', 'settings', 'billing.usage', 'inbox.index'];

    public function test_existing_businesses_get_documented_defaults_without_rows(): void
    {
        [, $business] = $this->memberWithBusiness('Legacy Shop', 'legacy-shop');

        $effective = app(ModuleEntitlementService::class)->forBusiness($business);

        $this->assertSame([
            'chatbot' => true,
            'erp' => true,
            'crm' => false,
            'meta_ads_manager' => true,
            'comment_moderation' => false,
            'feeder_integration' => true,
        ], $effective);
        $this->assertSame(0, BusinessModuleEntitlement::query()->count());
    }

    public function test_entitlement_rows_are_unique_per_business_and_module(): void
    {
        [, $business] = $this->memberWithBusiness('Unique Shop', 'unique-shop');
        BusinessModuleEntitlement::query()->create(['business_id' => $business->id, 'module' => 'erp', 'is_enabled' => false]);

        $this->expectException(QueryException::class);
        BusinessModuleEntitlement::query()->create(['business_id' => $business->id, 'module' => 'erp', 'is_enabled' => true]);
    }

    public function test_platform_admin_can_view_and_update_module_access_with_audit(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberWithBusiness('Admin Target', 'admin-target');

        $this->actingAs($admin)
            ->get(route('admin.businesses.show', $business))
            ->assertOk()
            ->assertSee('Module access')
            ->assertSee('Meta Ads Manager')
            ->assertSee('Not yet available');

        $this->actingAs($admin)
            ->put(route('admin.businesses.modules.update', $business), [
                'modules' => $this->modulesPayload(['erp' => false, 'crm' => true]),
            ])
            ->assertRedirect(route('admin.businesses.show', $business))
            ->assertSessionHas('success');

        $effective = app(ModuleEntitlementService::class)->forBusiness($business);
        $this->assertFalse($effective['erp']);
        $this->assertTrue($effective['crm']);
        $this->assertTrue($effective['chatbot']);

        // Only changed modules are stored and audited.
        $this->assertSame(2, BusinessModuleEntitlement::query()->count());
        $this->assertSame($admin->id, BusinessModuleEntitlement::query()->where('module', 'erp')->value('updated_by_user_id'));

        $events = SecurityAuditEvent::query()->where('business_id', $business->id)->orderBy('id')->get();
        $this->assertSame(['business.module.disabled', 'business.module.enabled'], $events->pluck('event_type')->all());
        $this->assertSame('erp', $events[0]->metadata['module']);
        $this->assertSame($admin->id, $events[0]->user_id);

        // Re-submitting the same state is a no-op: no new audit rows.
        $this->actingAs($admin)
            ->put(route('admin.businesses.modules.update', $business), [
                'modules' => $this->modulesPayload(['erp' => false, 'crm' => true]),
            ])
            ->assertSessionHas('success', 'No module access changes.');
        $this->assertSame(2, SecurityAuditEvent::query()->where('business_id', $business->id)->count());
    }

    public function test_admin_update_rejects_unknown_or_missing_modules(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $business] = $this->memberWithBusiness('Validation Shop', 'validation-shop');

        $this->actingAs($admin)
            ->put(route('admin.businesses.modules.update', $business), [
                'modules' => $this->modulesPayload() + ['billing' => '0'],
            ])
            ->assertSessionHasErrors('modules');

        $payload = $this->modulesPayload();
        unset($payload['erp']);
        $this->actingAs($admin)
            ->put(route('admin.businesses.modules.update', $business), ['modules' => $payload])
            ->assertSessionHasErrors('modules.erp');

        $this->actingAs($admin)
            ->put(route('admin.businesses.modules.update', $business), [
                'modules' => $this->modulesPayload(['erp' => 'maybe']),
            ])
            ->assertSessionHasErrors('modules.erp');

        $this->assertSame(0, BusinessModuleEntitlement::query()->count());
    }

    public function test_tenant_users_cannot_view_or_change_entitlements(): void
    {
        [$user, $business] = $this->memberWithBusiness('Tenant Shop', 'tenant-shop');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('admin.businesses.show', $business))
            ->assertForbidden();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('admin.businesses.modules.update', $business), [
                'modules' => $this->modulesPayload(['crm' => true]),
            ])
            ->assertForbidden();

        $this->assertSame(0, BusinessModuleEntitlement::query()->count());
        $this->assertFalse(app(ModuleEntitlementService::class)->isEnabled($business, BusinessModule::Crm));
    }

    public function test_service_refuses_non_admin_updates(): void
    {
        [$user, $business] = $this->memberWithBusiness('Service Shop', 'service-shop');

        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(ModuleEntitlementService::class)->update($business, ['erp' => false], $user);
    }

    public function test_tenant_a_settings_never_affect_tenant_b(): void
    {
        $user = User::factory()->create();
        $shopA = $this->makeBusiness('Shop A', 'shop-a');
        $shopB = $this->makeBusiness('Shop B', 'shop-b');
        app(BusinessService::class)->addMembership($shopA, $user, self::ROLE);
        app(BusinessService::class)->addMembership($shopB, $user, self::ROLE);

        $this->setModules($shopA, ['erp' => false]);

        $this->assertFalse(app(ModuleEntitlementService::class)->isEnabled($shopA, BusinessModule::Erp));
        $this->assertTrue(app(ModuleEntitlementService::class)->isEnabled($shopB, BusinessModule::Erp));

        $this->actingAs($user)->withSession($this->businessSession($shopA))
            ->get(route('suppliers.index'))->assertForbidden();
        $this->actingAs($user)->withSession($this->businessSession($shopB))
            ->get(route('suppliers.index'))->assertOk();

        // A Tenant A-only user cannot borrow Tenant B's enabled modules via a client-supplied id.
        $aOnly = User::factory()->create();
        app(BusinessService::class)->addMembership($shopA, $aOnly, self::ROLE);

        $this->actingAs($aOnly)->withSession($this->businessSession($shopA))
            ->get(route('suppliers.index', ['business_id' => $shopB->id]))->assertForbidden();
        $this->actingAs($aOnly)->withSession($this->businessSession($shopA))
            ->withHeader(BusinessContext::HEADER_NAME, (string) $shopB->id)
            ->get(route('suppliers.index'))->assertForbidden();

        // Tenant B's module rows are untouched by Tenant A's change.
        $this->assertSame(0, BusinessModuleEntitlement::query()->where('business_id', $shopB->id)->count());
    }

    public function test_disabled_erp_blocks_backoffice_but_keeps_shared_core(): void
    {
        [$user, $business] = $this->memberWithBusiness('ERP Off', 'erp-off');
        $this->setModules($business, ['erp' => false]);

        foreach (self::ERP_ROUTES as $route) {
            $this->actingAs($user)->withSession($this->businessSession($business))
                ->get(route($route))->assertForbidden();
        }

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->post(route('suppliers.store'), ['name' => 'Blocked supplier', 'is_active' => '1'])
            ->assertForbidden();

        foreach (self::SHARED_CORE_ROUTES as $route) {
            $this->actingAs($user)->withSession($this->businessSession($business))
                ->get(route($route))->assertOk();
        }

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('href="/suppliers"', false)
            ->assertDontSee('href="/inventory"', false)
            ->assertSee('href="/products"', false)
            ->assertSee('href="/chatbot"', false);
    }

    public function test_enabled_modules_keep_working_by_default(): void
    {
        [$user, $business] = $this->memberWithBusiness('All On', 'all-on');

        foreach ([...self::ERP_ROUTES, 'chatbot.index', 'conversations', 'integrations.meta-ads.show', 'integrations.feeder.show'] as $route) {
            $this->actingAs($user)->withSession($this->businessSession($business))
                ->get(route($route))->assertOk();
        }
    }

    public function test_disabled_chatbot_blocks_screens_and_browser_chat_api(): void
    {
        [$user, $business] = $this->memberWithBusiness('Chatbot Off', 'chatbot-off');
        $this->setModules($business, ['chatbot' => false]);

        // Staff conversation access is covered by ChatbotDisabledStaffMessagingTest.
        foreach (['chatbot.index', 'chatbot.faqs.index', 'chatbot.analytics', 'follow-ups.settings', 'conversations.proof'] as $route) {
            $this->actingAs($user)->withSession($this->businessSession($business))
                ->get(route($route))->assertForbidden();
        }

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->postJson('/api/chat/conversations', [])
            ->assertForbidden()
            ->assertJsonPath('module', 'chatbot');

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('href="/chatbot"', false)
            ->assertDontSee('AI messaging activity')
            ->assertSee('href="/inventory"', false);

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->getJson(route('workspace.search', ['q' => 'cu']))
            ->assertOk()
            ->assertJsonMissing(['key' => 'conversations']);
    }

    public function test_navigation_module_mapping_follows_route_middleware(): void
    {
        $this->assertSame('erp', Navigation::moduleForRoute('suppliers.index'));
        $this->assertSame('chatbot', Navigation::moduleForRoute('follow-ups.settings'));
        $this->assertSame('meta_ads_manager', Navigation::moduleForRoute('integrations.meta-ads.show'));
        $this->assertSame('feeder_integration', Navigation::moduleForRoute('integrations.feeder.show'));
        $this->assertNull(Navigation::moduleForRoute('products.index'));
        $this->assertNull(Navigation::moduleForRoute('orders.index'));
        $this->assertNull(Navigation::moduleForRoute('integrations.commerce.index'));
    }

    public function test_disabled_chatbot_stores_inbound_whatsapp_without_ai_or_reply(): void
    {
        $this->configureMeta();
        [, $business] = $this->memberWithBusiness('WA Off', 'wa-off');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $this->setModules($business, ['chatbot' => false]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $provider->shouldNotReceive('generate');
        $this->app->instance(AIProviderInterface::class, $provider);
        Http::fake();

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->whatsAppPayload('wamid.OFF1', 'Hello'));
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->sole();
        $this->assertSame('Hello', $customer->content);
        $this->assertTrue((bool) data_get($customer->metadata, 'ai_suppressed'));
        $this->assertTrue((bool) data_get($customer->metadata, 'chatbot_module_disabled'));
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        Http::assertNothingSent();

        $connection->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $connection->status);
        $this->assertTrue((bool) $connection->outbound_enabled);
    }

    public function test_disabled_chatbot_stores_inbound_media_without_download(): void
    {
        $this->configureMeta();
        [, $business] = $this->memberWithBusiness('WA Media Off', 'wa-media-off');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $this->setModules($business, ['chatbot' => false]);
        Http::fake();

        $payload = $this->whatsAppPayload('wamid.IMG1', 'unused');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
            'from' => '94771112222',
            'id' => 'wamid.IMG1',
            'timestamp' => (string) time(),
            'type' => 'image',
            'image' => ['id' => 'media-123', 'caption' => 'Do you have this?'],
        ];

        $event = $this->makeWebhookEvent($business->id, $connection->id, $payload);
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->sole();
        $this->assertSame('Do you have this?', $customer->content);
        $this->assertSame('media-123', data_get($customer->metadata, 'provider_media_id'));
        $this->assertTrue((bool) data_get($customer->metadata, 'chatbot_module_disabled'));
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        Http::assertNothingSent();
    }

    public function test_queued_auto_reply_is_cancelled_when_chatbot_disabled_before_dispatch(): void
    {
        $this->configureMeta();
        [, $business] = $this->memberWithBusiness('Queue Off', 'queue-off');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        $queued = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Queued before disable',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
        ]);

        $this->setModules($business, ['chatbot' => false]);
        Http::fake();

        $result = app(WhatsAppOutboundDispatcher::class)->dispatchNow($queued->id);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $result->delivery_status);
        $this->assertStringContainsString('Chatbot module is disabled', (string) $result->delivery_error);
        Http::assertNothingSent();
    }

    public function test_follow_ups_do_not_schedule_or_send_when_chatbot_disabled(): void
    {
        [, $business] = $this->memberWithBusiness('Follow Off', 'follow-off');
        $this->activateChatbot($business);
        app(FollowUpSettingsService::class)->update($business, [
            'is_enabled' => true,
            'delay_minutes' => 15,
            'max_follow_ups' => 1,
            'message_template' => 'Checking in.',
            'cancel_on_order' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'external_id' => '94771111111',
            'status' => ConversationStatus::AiHandling->value,
            'last_customer_inbound_at' => now()->subHours(3),
            'follow_up_eligible_at' => now()->subHours(3),
        ]);

        $followUp = ConversationFollowUp::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'sequence' => 1,
            'status' => FollowUpStatus::Scheduled->value,
            'scheduled_at' => now()->subMinute(),
            'idempotency_key' => 'followup-module-off',
        ]);

        $this->setModules($business, ['chatbot' => false]);
        $service = app(ConversationFollowUpService::class);

        $this->assertSame(0, $service->scanBusiness($business, CarbonImmutable::now('Asia/Colombo')));

        $result = $service->dispatchDue($followUp);
        $this->assertSame(FollowUpStatus::Skipped, $result->status);
        $this->assertSame('chatbot_module_disabled', $result->cancel_reason);
        $this->assertNull($result->sent_message_id);
    }

    public function test_disabled_meta_ads_blocks_routes_and_sync_but_keeps_connection(): void
    {
        [$user, $business] = $this->memberWithBusiness('Ads Off', 'ads-off');
        app(MetaMarketingConnectionService::class)->connect($business, [
            'access_token' => 'EAAG_test',
            'ad_account_id' => 'act_999',
            'ad_account_name' => 'Test Account',
        ]);
        $this->setModules($business, ['meta_ads_manager' => false]);
        Http::fake();

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->get(route('integrations.meta-ads.show'))->assertForbidden();
        $this->actingAs($user)->withSession($this->businessSession($business))
            ->post(route('integrations.meta-ads.sync'))->assertForbidden();

        app()->call([new SyncMetaAdsSpend, 'handle']);
        Http::assertNothingSent();

        try {
            app(MetaAdsSpendSyncService::class)->syncBusiness($business);
            $this->fail('Expected ModuleDisabledException.');
        } catch (ModuleDisabledException $e) {
            $this->assertSame(BusinessModule::MetaAdsManager, $e->module);
        }

        $connection = MetaMarketingConnection::query()->where('business_id', $business->id)->sole();
        $this->assertSame('connected', $connection->status);
        $this->assertNull($connection->last_sync_at);
    }

    public function test_disabled_feeder_blocks_routes_and_catalog_reads_but_keeps_connection(): void
    {
        config([
            'feeder.base_url' => 'http://feeder.test',
            'feeder.client_id' => 'ic_exampleclient01',
            'feeder.client_secret' => 'iks_'.str_repeat('0', 64),
            'feeder.expected_environment' => 'test-local',
        ]);
        [$user, $business] = $this->memberWithBusiness('Feeder Off', 'feeder-off');
        $connection = FeederConnection::query()->create([
            'business_id' => $business->id,
            'grant_uuid' => 'ig_ABC123XYZ0',
            'grant_token' => 'igt_'.str_repeat('1', 64),
            'feeder_company_uuid' => 'ABC123XYZ0',
            'external_business_id' => 'test-local:ABC123XYZ0',
            'environment_namespace' => 'test-local',
            'external_tenant_id' => FeederConnectionService::externalTenantIdFor($business),
            'status' => FeederConnectionStatus::Connected,
            'company_name' => 'Example Reseller',
            'scopes' => ['catalog:read'],
            'authorized_at' => now(),
            'last_verified_at' => now(),
        ]);
        $this->setModules($business, ['feeder_integration' => false]);
        Http::fake();

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->get(route('integrations.feeder.show'))->assertForbidden();
        $this->actingAs($user)->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.revoke'))->assertForbidden();

        $result = app(FeederCatalogService::class)->discoveryProductsForBusiness($business);
        $this->assertSame(FeederCatalogService::CACHE_STATUS_DISCONNECTED, $result['status']);
        $this->assertSame([], $result['products']);
        Http::assertNothingSent();

        $this->assertSame(FeederConnectionStatus::Connected, $connection->fresh()->status);
        $this->assertNull($connection->fresh()->revoked_at);
    }

    public function test_module_access_and_billing_eligibility_stay_independent(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);
        [, $business] = $this->memberWithBusiness('Billing Split', 'billing-split');
        $eligibility = app(AiUsageEligibilityService::class);

        $before = $eligibility->evaluate($business);

        // Toggling modules never creates billing records or changes AI eligibility.
        $this->setModules($business, ['chatbot' => false, 'erp' => false]);
        $this->setModules($business, ['chatbot' => true, 'erp' => true]);

        $this->assertSame($before['eligible'], $eligibility->evaluate($business)['eligible']);
        $this->assertSame($before['code'] ?? null, $eligibility->evaluate($business)['code'] ?? null);
        $this->assertSame(0, $business->billingPlanAssignments()->count());

        // An inactive business stays blocked even with every module enabled.
        [$user, $inactive] = $this->memberWithBusiness('Inactive Shop', 'inactive-shop');
        app(BusinessService::class)->deactivate($inactive);
        $this->assertTrue(app(ModuleEntitlementService::class)->isEnabled($inactive, BusinessModule::Erp));

        $response = $this->actingAs($user)->withSession($this->businessSession($inactive))
            ->get(route('suppliers.index'));
        $this->assertNotSame(200, $response->getStatusCode());
    }

    /**
     * @param  array<string, bool|string>  $overrides
     * @return array<string, string>
     */
    private function modulesPayload(array $overrides = []): array
    {
        $payload = [];
        foreach (BusinessModule::cases() as $module) {
            $payload[$module->value] = $module->defaultEnabled() ? '1' : '0';
        }

        foreach ($overrides as $key => $value) {
            $payload[$key] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }

        return $payload;
    }

    /**
     * @param  array<string, bool>  $modules
     */
    private function setModules(Business $business, array $modules): void
    {
        $admin = User::factory()->platformAdmin()->create();
        app(ModuleEntitlementService::class)->update($business, $modules, $admin);
    }

    private function configureMeta(): void
    {
        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.graph_version' => 'v21.0',
            'meta.http_timeout' => 10,
            'meta.whatsapp.customer_service_window_hours' => 24,
            'meta.whatsapp.fallback_template_name' => null,
        ]);
    }

    private function connectWhatsApp(Business $business, string $phoneNumberId): PlatformConnection
    {
        $this->activateChatbot($business);

        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => $phoneNumberId,
            'display_name' => 'WA '.$phoneNumberId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'EAAG-test-token',
                'phone_number_id' => $phoneNumberId,
            ],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeWebhookEvent(int $businessId, int $connectionId, array $payload): PlatformWebhookEvent
    {
        return PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'platform_connection_id' => $connectionId,
            'business_id' => $businessId,
            'dedupe_key' => 'whatsapp_business:'.uniqid('evt_', true),
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function whatsAppPayload(string $wamid, string $text): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => 'phone-1'],
                        'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => '94771112222']],
                        'messages' => [[
                            'from' => '94771112222',
                            'id' => $wamid,
                            'timestamp' => (string) time(),
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness($name, $slug);
        app(BusinessService::class)->addMembership($business, $user, self::ROLE);

        return [$user, $business];
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create(['name' => $name, 'slug' => $slug]);
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
