<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Jobs\DispatchWhatsAppOutboundMessage;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

/**
 * Manual WhatsApp Cloud API connection — auth, isolation, verification, token safety.
 *
 * Meta HTTP is mocked. These tests are not live Meta verification.
 */
class WhatsAppManualConnectionTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    private const TOKEN = 'EAAG-manual-secret-token-never-leak';

    public function test_unauthenticated_users_cannot_manual_connect(): void
    {
        $this->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertRedirect(route('sign-in'));
    }

    public function test_setup_page_shows_manual_form_without_oauth_config(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertOk()
            ->assertSee('Inbound webhook readiness (platform)', false)
            ->assertSee('META_APP_SECRET', false)
            ->assertSee('META_WEBHOOK_VERIFY_TOKEN', false)
            ->assertSee('Manual WhatsApp Cloud API connection', false)
            ->assertSee('WhatsApp Business Account ID (WABA ID)', false)
            ->assertSee('Phone Number ID', false)
            ->assertSee('Access Token', false)
            ->assertSee('Do not enter Meta App Secret', false)
            ->assertDontSee(self::TOKEN, false)
            ->assertDontSee('Authorize with Meta', false);
    }

    public function test_inactive_membership_cannot_manual_connect(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_successful_manual_connect_encrypts_token_and_never_returns_it(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->fakeSuccessfulMetaVerification();

        Log::spy();

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload());

        $response->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'));
        $response->assertSessionHas('success');
        $this->assertStringNotContainsString(self::TOKEN, (string) session('success'));

        $connection = PlatformConnection::query()
            ->where('business_id', $business->id)
            ->where('platform', PlatformIdentifier::WhatsappBusiness->value)
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame(PlatformConnectionStatus::Connected, $connection->status);
        $this->assertSame('123456789012345', $connection->external_account_id);
        $this->assertTrue($connection->outbound_enabled);
        $this->assertTrue($connection->webhook_subscribed);
        $this->assertSame(self::TOKEN, $connection->credentials['access_token'] ?? null);
        $this->assertSame('manual', data_get($connection->provider_metadata, 'connection_method'));

        $raw = DB::table('platform_connections')->where('id', $connection->id)->value('credentials');
        $this->assertIsString($raw);
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw);
        $this->assertStringContainsString(self::TOKEN, Crypt::decryptString($raw));

        $followUp = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'));

        $followUp->assertOk()
            ->assertSee('Connected', false)
            ->assertSee('123456789012345', false)
            ->assertDontSee(self::TOKEN, false)
            ->assertDontSee('value="'.self::TOKEN.'"', false);

        $array = $connection->toArray();
        $this->assertArrayNotHasKey('credentials', $array);
        $this->assertStringNotContainsString(self::TOKEN, $connection->toJson());

        Log::shouldNotHaveReceived('info', function (...$args) {
            return str_contains(json_encode($args), self::TOKEN);
        });
        Log::shouldNotHaveReceived('warning', function (...$args) {
            return str_contains(json_encode($args), self::TOKEN);
        });
        Log::shouldNotHaveReceived('error', function (...$args) {
            return str_contains(json_encode($args), self::TOKEN);
        });
    }

    public function test_invalid_token_is_rejected_without_persisting_connection(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'error' => [
                    'message' => 'Invalid OAuth access token.',
                    'type' => 'OAuthException',
                    'code' => 190,
                ],
            ], 401),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('manual_connect');

        $this->assertSame(0, PlatformConnection::query()->where('business_id', $business->id)->count());
        $this->assertNull(session()->getOldInput('access_token'));
    }

    public function test_mismatched_phone_number_under_waba_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Http::fake([
            'graph.facebook.com/*/123456789012345*' => Http::response([
                'id' => '123456789012345',
                'display_phone_number' => '+94 77 000 0000',
                'verified_name' => 'Shop A',
            ], 200),
            'graph.facebook.com/*/987654321098765*' => Http::response([
                'id' => '987654321098765',
                'name' => 'Other WABA',
                'phone_numbers' => [
                    'data' => [
                        ['id' => '999999999999999', 'display_phone_number' => '+94 77 111 1111'],
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('manual_connect');

        $this->assertSame(0, PlatformConnection::query()->where('business_id', $business->id)->count());
    }

    public function test_invalid_waba_id_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Http::fake([
            'graph.facebook.com/*/123456789012345*' => Http::response([
                'id' => '123456789012345',
                'display_phone_number' => '+94 77 000 0000',
                'verified_name' => 'Shop A',
            ], 200),
            'graph.facebook.com/*/987654321098765*' => Http::response([
                'error' => [
                    'message' => 'Unsupported get request',
                    'code' => 100,
                ],
            ], 404),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertSessionHasErrors('manual_connect');

        $this->assertSame(0, PlatformConnection::query()->where('business_id', $business->id)->count());
    }

    public function test_cross_tenant_cannot_claim_another_business_active_phone_number(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        app(PlatformConnectionService::class)->recordConnection($businessA, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'Shop A WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'other-token', 'phone_number_id' => '123456789012345'],
            'outbound_enabled' => true,
        ]);

        $this->fakeSuccessfulMetaVerification();

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('manual_connect');

        $this->assertSame(
            0,
            PlatformConnection::query()->where('business_id', $businessB->id)->count()
        );
    }

    public function test_cross_tenant_cannot_mutate_foreign_connection(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $foreign = app(PlatformConnectionService::class)->recordConnection($businessB, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '555555555555555',
            'display_name' => 'Foreign WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'foreign-token'],
            'outbound_enabled' => true,
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.connections.disconnect', $foreign))
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $foreign->status);
        $this->assertNotNull($foreign->credentials);
    }

    public function test_reconnect_replaces_token_for_same_phone_number(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $existing = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'Old name',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'EAAG-old-token',
                'phone_number_id' => '123456789012345',
                'waba_id' => '987654321098765',
            ],
            'outbound_enabled' => true,
            'webhook_subscribed' => true,
        ]);

        $this->fakeSuccessfulMetaVerification();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHas('success');

        $this->assertSame(1, PlatformConnection::query()->where('business_id', $business->id)->count());

        $existing->refresh();
        $this->assertSame(self::TOKEN, $existing->credentials['access_token'] ?? null);
        $this->assertSame(PlatformConnectionStatus::Connected, $existing->status);
        $this->assertNull($existing->disconnected_at);
        $this->assertTrue($existing->outbound_enabled);
    }

    public function test_webhook_subscription_failure_still_saves_verified_connection(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/subscribed_apps')) {
                return Http::response([
                    'error' => ['message' => '(#100) Invalid parameter', 'code' => 100],
                ], 400);
            }

            if (str_contains($url, '/123456789012345')) {
                return Http::response([
                    'id' => '123456789012345',
                    'display_phone_number' => '+94 77 000 0000',
                    'verified_name' => 'Shop A WA',
                ], 200);
            }

            if (str_contains($url, '/987654321098765')) {
                return Http::response([
                    'id' => '987654321098765',
                    'name' => 'Shop A WABA',
                    'phone_numbers' => [
                        'data' => [
                            [
                                'id' => '123456789012345',
                                'display_phone_number' => '+94 77 000 0000',
                                'verified_name' => 'Shop A WA',
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['error' => ['message' => 'unexpected']], 500);
        });

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHas('success');

        $connection = PlatformConnection::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($connection);
        $this->assertSame(PlatformConnectionStatus::Connected, $connection->status);
        $this->assertFalse($connection->webhook_subscribed);
        $this->assertNotEmpty(data_get($connection->provider_metadata, 'webhook_subscription_note'));
    }

    public function test_disconnect_stops_outbound_and_preserves_conversation_history(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->activateChatbot($business);

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'Shop A WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => self::TOKEN,
                'phone_number_id' => '123456789012345',
            ],
            'outbound_enabled' => true,
            'webhook_subscribed' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'status' => 'ai_handling',
            'platform_connection_id' => $connection->id,
            'external_id' => '94770000000',
            'customer_phone' => '94770000000',
            'last_customer_inbound_at' => now(),
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => 'Hello from shop',
            'visibility' => MessageVisibility::Customer->value,
            'delivery_status' => MessageDeliveryStatus::Queued->value,
            'auto_reply' => true,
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
        $this->assertFalse($connection->outbound_enabled);
        $this->assertFalse($connection->webhook_subscribed);

        $this->assertDatabaseHas('conversations', ['id' => $conversation->id]);
        $this->assertDatabaseHas('messages', ['id' => $message->id, 'content' => 'Hello from shop']);

        Http::fake();
        $result = app(WhatsAppOutboundDispatcher::class)->dispatchNow($message->id);
        $this->assertSame(MessageDeliveryStatus::ActionRequired, $result->delivery_status);
        Http::assertNothingSent();
    }

    public function test_queued_outbound_rechecks_connection_before_send(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->activateChatbot($business);

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'Shop A WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => self::TOKEN,
                'phone_number_id' => '123456789012345',
            ],
            'outbound_enabled' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'status' => 'ai_handling',
            'platform_connection_id' => $connection->id,
            'external_id' => '94770000000',
            'customer_phone' => '94770000000',
            'last_customer_inbound_at' => now(),
        ]);

        $message = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => 'Queued reply',
            'visibility' => MessageVisibility::Customer->value,
            'delivery_status' => MessageDeliveryStatus::Queued->value,
            'auto_reply' => true,
        ]);

        app(PlatformConnectionService::class)->disconnect($connection, $business, confirmed: true);

        Http::fake();
        Queue::fake();

        (new DispatchWhatsAppOutboundMessage($message->id))->handle(app(WhatsAppOutboundDispatcher::class));

        $message->refresh();
        $this->assertSame(MessageDeliveryStatus::ActionRequired, $message->delivery_status);
        Http::assertNothingSent();
    }

    public function test_validation_rejects_missing_fields_and_app_secret(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.manual-connect'), [
                'waba_id' => '',
                'phone_number_id' => 'not-numeric',
                'access_token' => 'short',
                'app_secret' => 'should-never-be-accepted',
            ])
            ->assertSessionHasErrors(['waba_id', 'phone_number_id', 'access_token', 'app_secret']);
    }

    /**
     * @return array{waba_id: string, phone_number_id: string, access_token: string}
     */
    private function validPayload(): array
    {
        return [
            'waba_id' => '987654321098765',
            'phone_number_id' => '123456789012345',
            'access_token' => self::TOKEN,
        ];
    }

    private function fakeSuccessfulMetaVerification(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/subscribed_apps')) {
                return Http::response(['success' => true], 200);
            }

            if (str_contains($url, '/123456789012345')) {
                return Http::response([
                    'id' => '123456789012345',
                    'display_phone_number' => '+94 77 000 0000',
                    'verified_name' => 'Shop A WA',
                ], 200);
            }

            if (str_contains($url, '/987654321098765')) {
                return Http::response([
                    'id' => '987654321098765',
                    'name' => 'Shop A WABA',
                    'phone_numbers' => [
                        'data' => [
                            [
                                'id' => '123456789012345',
                                'display_phone_number' => '+94 77 000 0000',
                                'verified_name' => 'Shop A WA',
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['error' => ['message' => 'unexpected url '.$url]], 500);
        });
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
