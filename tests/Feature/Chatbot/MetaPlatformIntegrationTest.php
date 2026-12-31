<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\OAuthStateService;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthState;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

/**
 * Official Meta OAuth state, connection uniqueness, and webhook foundation.
 */
class MetaPlatformIntegrationTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const TEST_ROLE = 'owner';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.webhook_verify_token' => 'verify-token-test',
            'meta.oauth_redirect_uri' => 'https://sellora.test/integrations/meta/oauth/callback',
            'meta.graph_version' => 'v21.0',
            'meta.oauth_live_enabled' => true,
            'meta.messenger_oauth_enabled' => false,
            'meta.instagram_oauth_enabled' => false,
        ]);
    }

    public function test_whatsapp_setup_shows_authorize_when_meta_is_configured(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertOk()
            ->assertSee('Authorize with Meta', false)
            ->assertSee('Prerequisites', false)
            ->assertSee('Inbound webhook readiness (platform)', false)
            ->assertSee('Webhook signature verification and GET challenge token are configured', false)
            ->assertDontSee('test-app-secret', false)
            ->assertDontSee('verify-token-test', false);
    }

    public function test_oauth_start_redirects_to_allowed_meta_host_with_persisted_state(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.meta.oauth.start', 'whatsapp_business'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringContainsString('https://www.facebook.com/v21.0/dialog/oauth', $location);
        $this->assertStringContainsString('client_id=test-app-id', $location);
        $this->assertStringNotContainsString('test-app-secret', $location);

        $this->assertSame(1, PlatformOAuthState::query()->count());
        $state = PlatformOAuthState::query()->first();
        $this->assertSame($business->id, $state->business_id);
        $this->assertSame($user->id, $state->user_id);
        $this->assertSame(PlatformIdentifier::WhatsappBusiness, $state->platform);
        $this->assertNull($state->consumed_at);
        $this->assertStringContainsString('state='.$state->state, $location);
    }

    public function test_oauth_callback_rejects_replayed_state(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::WhatsappBusiness);
        app(OAuthStateService::class)->consume($state->state, PlatformIdentifier::WhatsappBusiness);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'unused-code',
            ]))
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('oauth');
    }

    public function test_oauth_callback_completes_whatsapp_connection_without_exposing_token(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::WhatsappBusiness);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-secret-token',
                'token_type' => 'bearer',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-1'], 200),
            'graph.facebook.com/*/me/businesses*' => Http::response([
                'data' => [[
                    'id' => 'biz-1',
                    'name' => 'Meta Biz',
                    'owned_whatsapp_business_accounts' => [
                        'data' => [[
                            'id' => 'waba-1',
                            'name' => 'WABA',
                            'phone_numbers' => [
                                'data' => [[
                                    'id' => 'phone-1',
                                    'display_phone_number' => '+94770000000',
                                    'verified_name' => 'Sellora Shop',
                                ]],
                            ],
                        ]],
                    ],
                ]],
            ], 200),
            'graph.facebook.com/*/waba-1/subscribed_apps*' => Http::response(['success' => true], 200),
        ]);

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-1',
            ]));

        $response->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHas('success')
            ->assertSessionMissing('errors');

        $connection = PlatformConnection::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($connection);
        $this->assertSame('phone-1', $connection->external_account_id);
        $this->assertSame(PlatformConnectionStatus::Connected, $connection->status);
        $this->assertTrue($connection->outbound_enabled);
        $this->assertSame('EAAG-secret-token', $connection->credentials['access_token'] ?? null);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertOk()
            ->assertSee('Sellora Shop', false)
            ->assertDontSee('EAAG-secret-token', false);
    }

    public function test_cross_tenant_cannot_claim_active_external_account(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        app(PlatformConnectionService::class)->recordConnection($businessA, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-shared',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'a-token'],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already linked to another Sellora business');

        app(PlatformConnectionService::class)->upsertActiveConnection($businessB, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-shared',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'b-token'],
        ]);
    }

    public function test_webhook_challenge_verification(): void
    {
        $this->get(route('integrations.meta.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'verify-token-test',
            'hub.challenge' => 'challenge-123',
        ]))
            ->assertOk()
            ->assertSee('challenge-123', false);

        $this->get(route('integrations.meta.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'wrong',
            'hub.challenge' => 'challenge-123',
        ]))->assertForbidden();
    }

    public function test_webhook_challenge_rejects_when_verify_token_not_configured(): void
    {
        config(['meta.webhook_verify_token' => '']);

        $this->get(route('integrations.meta.webhook.verify', [
            'hub.mode' => 'subscribe',
            'hub.verify_token' => 'anything',
            'hub.challenge' => 'challenge-123',
        ]))->assertForbidden();
    }

    public function test_webhook_rejects_when_app_secret_not_configured(): void
    {
        config(['meta.app_secret' => '']);

        $payload = ['object' => 'whatsapp_business_account', 'entry' => []];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'irrelevant'),
            ],
            $raw
        )->assertForbidden();

        $this->assertSame(0, PlatformWebhookEvent::query()->count());
    }

    public function test_webhook_rejects_missing_signature_header(): void
    {
        $payload = ['object' => 'whatsapp_business_account', 'entry' => []];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $raw
        )->assertForbidden();

        $this->assertSame(0, PlatformWebhookEvent::query()->count());
    }

    public function test_webhook_rejects_malformed_json_with_valid_signature(): void
    {
        $raw = '{not-json';
        $sig = 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret');

        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
            ],
            $raw
        )->assertStatus(400);

        $this->assertSame(0, PlatformWebhookEvent::query()->count());
    }

    public function test_webhook_rejects_invalid_signature_and_accepts_valid_payload_durably(): void
    {
        Queue::fake();

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        unset($user);

        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-1',
            'display_name' => 'WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'token'],
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => 'phone-1'],
                        'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => '94771112222']],
                        'messages' => [[
                            'from' => '94771112222',
                            'id' => 'wamid.TEST1',
                            'timestamp' => '1710000000',
                            'type' => 'text',
                            'text' => ['body' => 'Hello from WhatsApp'],
                        ]],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret');

        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256=deadbeef',
            ],
            $raw
        )->assertForbidden();

        $this->assertSame(0, PlatformWebhookEvent::query()->count());

        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
            ],
            $raw
        )
            ->assertOk()
            ->assertSee('EVENT_RECEIVED', false);

        $event = PlatformWebhookEvent::query()->first();
        $this->assertNotNull($event);
        $this->assertSame('accepted', $event->status);
        $this->assertSame($business->id, $event->business_id);
        $this->assertStringContainsString('wamid.TEST1', (string) $event->dedupe_key);

        Queue::assertPushed(ProcessPlatformWebhookEvent::class);

        // Replay / duplicate delivery while still accepted — requeue for recovery.
        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
            ],
            $raw
        )->assertOk();

        $this->assertSame(1, PlatformWebhookEvent::query()->count());
        Queue::assertPushed(ProcessPlatformWebhookEvent::class, 2);
    }

    public function test_status_only_webhook_is_processed_without_creating_customer_messages(): void
    {
        Queue::fake();

        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-1',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'token', 'phone_number_id' => 'phone-1'],
            'outbound_enabled' => true,
        ]);

        $conversation = app(PlatformConversationResolver::class)->findOrCreateForInbound($connection, '94771112222');
        $outbound = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_message_id' => 'wamid.STATUS1',
            'provider_accepted_at' => now(),
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'phone-1'],
                        'statuses' => [[
                            'id' => 'wamid.STATUS1',
                            'status' => 'delivered',
                            'timestamp' => (string) time(),
                            'recipient_id' => '94771112222',
                        ]],
                    ],
                ]],
            ]],
        ];

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'platform_connection_id' => $connection->id,
            'business_id' => $business->id,
            'dedupe_key' => 'whatsapp_business:status:wamid.STATUS1:delivered',
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $event->refresh();
        $outbound->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame(
            MessageDeliveryStatus::Delivered,
            $outbound->delivery_status
        );
        $this->assertSame(0, $conversation->messages()->where('role', 'customer')->count());
    }

    public function test_unknown_phone_number_id_is_ignored_without_creating_conversations(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-known',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'token', 'phone_number_id' => 'phone-known'],
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'phone-unknown'],
                        'messages' => [[
                            'from' => '94771112222',
                            'id' => 'wamid.UNKNOWN1',
                            'type' => 'text',
                            'text' => ['body' => 'Hello'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'dedupe_key' => 'whatsapp_business:wamid.UNKNOWN1',
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $event->refresh();
        $this->assertSame('ignored', $event->status);
        $this->assertStringContainsString('No active platform connection', (string) $event->error_message);
        $this->assertSame(0, Conversation::query()->where('business_id', $business->id)->where('channel', 'whatsapp_business')->count());
    }

    public function test_platform_conversation_resolver_keeps_internal_web_chats_distinct(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-1',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'token'],
        ]);

        $web = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
            'platform_connection_id' => null,
        ]);

        $external = app(PlatformConversationResolver::class)->findOrCreateForInbound(
            $connection,
            '94771112222',
            customerName: 'Customer',
            customerPhone: '94771112222',
        );

        $this->assertNotSame($web->id, $external->id);
        $this->assertTrue($web->isInternalStaffChannel());
        $this->assertFalse($external->isInternalStaffChannel());
        $this->assertSame($connection->id, $external->platform_connection_id);
        $this->assertSame('whatsapp_business', $external->channel);
    }

    public function test_inbound_processing_suppresses_ai_when_needs_human(): void
    {
        Queue::fake();

        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->activateChatbot($business);
        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-1',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'token'],
        ]);

        $conversation = app(PlatformConversationResolver::class)->findOrCreateForInbound(
            $connection,
            '94771112222',
        );
        $conversation->forceFill([
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
        ])->save();

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => 'phone-1'],
                        'messages' => [[
                            'from' => '94771112222',
                            'id' => 'wamid.HUMAN1',
                            'type' => 'text',
                            'text' => ['body' => 'Still waiting'],
                        ]],
                    ],
                ]],
            ]],
        ];

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'platform_connection_id' => $connection->id,
            'business_id' => $business->id,
            'dedupe_key' => 'whatsapp_business:wamid.HUMAN1',
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $event->refresh();
        $this->assertSame('processed', $event->status);

        $customer = $conversation->messages()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertSame('Still waiting', $customer->content);
        $this->assertTrue((bool) data_get($customer->metadata, 'ai_suppressed'));
        $this->assertSame(0, $conversation->messages()->where('role', 'assistant')->count());
    }

    public function test_messenger_oauth_start_is_honestly_unavailable_when_flag_off(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.meta.oauth.start', 'facebook_messenger'))
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertSessionHasErrors('oauth');
    }

    public function test_oauth_start_refuses_when_live_flag_disabled(): void
    {
        config(['meta.oauth_live_enabled' => false]);

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.meta.oauth.start', 'whatsapp_business'))
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('oauth');
    }

    public function test_messenger_webhook_without_connection_is_ignored_not_routed_through_whatsapp(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'page-1',
                'messaging' => [[
                    'sender' => ['id' => 'user-1'],
                    'recipient' => ['id' => 'page-1'],
                    'message' => [
                        'mid' => 'mid.MESSENGER1',
                        'text' => 'Hello from Messenger',
                    ],
                ]],
            ]],
        ];

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::FacebookMessenger,
            'business_id' => $business->id,
            'dedupe_key' => 'facebook_messenger:mid.MESSENGER1',
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $event->refresh();
        $this->assertSame('ignored', $event->status);
        $this->assertStringContainsString('No active platform connection', (string) $event->error_message);
        $this->assertSame(0, Conversation::query()->where('business_id', $business->id)->count());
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
}
