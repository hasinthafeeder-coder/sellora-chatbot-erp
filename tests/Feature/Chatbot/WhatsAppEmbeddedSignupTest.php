<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * WhatsApp Embedded Signup v4 — Tech Provider connect, encrypt, subscribe, disconnect.
 *
 * Meta HTTP is mocked. These tests are not live Meta verification.
 */
class WhatsAppEmbeddedSignupTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'EAAG-embedded-secret-token-never-leak';

    private const CODE = 'embedded-signup-exchange-code';

    private const APP_SECRET = 'test-meta-app-secret-never-leak';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => self::APP_SECRET,
            'meta.graph_version' => 'v21.0',
            'meta.whatsapp.embedded_signup_enabled' => true,
            'meta.whatsapp.embedded_signup_config_id' => 'test-es-config-id',
        ]);
    }

    public function test_unauthenticated_users_cannot_complete_embedded_signup(): void
    {
        $this->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload())
            ->assertRedirect(route('sign-in'));
    }

    public function test_setup_page_shows_embedded_signup_when_configured_without_leaking_secrets(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertOk()
            ->assertSee('Connect with Embedded Signup', false)
            ->assertSee('test-es-config-id', false)
            ->assertSee('test-app-id', false)
            ->assertDontSee(self::APP_SECRET, false)
            ->assertDontSee(self::TOKEN, false);
    }

    public function test_setup_page_hides_embedded_signup_launch_when_disabled(): void
    {
        config(['meta.whatsapp.embedded_signup_enabled' => false]);
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertOk()
            ->assertDontSee('Connect with Embedded Signup', false)
            ->assertSee('Embedded Signup is not enabled on this server', false);
    }

    public function test_manager_cannot_complete_embedded_signup(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        $manager = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $manager, 'manager');

        $this->actingAs($manager)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_agent_cannot_complete_embedded_signup(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        $agent = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $agent, 'agent');

        $this->actingAs($agent)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_successful_embedded_signup_encrypts_token_subscribes_and_registers(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        $this->fakeSuccessfulEmbeddedSignup();
        Log::spy();

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload());

        $response->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'));
        $response->assertSessionHas('success');
        $this->assertStringNotContainsString(self::TOKEN, (string) session('success'));
        $this->assertStringNotContainsString(self::CODE, (string) session('success'));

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
        $this->assertSame('embedded_signup', $connection->credentials['connection_method'] ?? null);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) ($connection->credentials['two_step_pin'] ?? ''));
        $this->assertSame('embedded_signup', data_get($connection->provider_metadata, 'connection_method'));
        $this->assertTrue((bool) data_get($connection->provider_metadata, 'phone_registered'));
        $this->assertArrayNotHasKey('two_step_pin', $connection->provider_metadata ?? []);

        $raw = DB::table('platform_connections')->where('id', $connection->id)->value('credentials');
        $this->assertIsString($raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw);
        $this->assertStringContainsString(self::TOKEN, Crypt::decryptString($raw));

        $followUp = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'whatsapp_business'));

        $followUp->assertOk()
            ->assertSee('Connected', false)
            ->assertDontSee(self::TOKEN, false);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/oauth/access_token')) {
                return false;
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['code'] ?? null) === self::CODE
                && ($query['client_id'] ?? null) === 'test-app-id'
                && ($query['client_secret'] ?? null) === self::APP_SECRET
                && ! array_key_exists('redirect_uri', $query);
        });

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/987654321098765/subscribed_apps')
            && $request->method() === 'POST');

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/123456789012345/register')
                && $request->method() === 'POST'
                && ($request['messaging_product'] ?? null) === 'whatsapp'
                && preg_match('/^\d{6}$/', (string) ($request['pin'] ?? '')) === 1;
        });

        Log::shouldNotHaveReceived('info', fn (...$args) => str_contains(json_encode($args), self::TOKEN));
        Log::shouldNotHaveReceived('warning', fn (...$args) => str_contains(json_encode($args), self::TOKEN));
        Log::shouldNotHaveReceived('error', fn (...$args) => str_contains(json_encode($args), self::TOKEN));
    }

    public function test_coexistence_signup_skips_cloud_api_phone_registration(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        $this->fakeSuccessfulEmbeddedSignup();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload([
                'event' => 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING',
            ]))
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHas('success');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/register'));

        $connection = PlatformConnection::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($connection);
        $this->assertTrue((bool) data_get($connection->provider_metadata, 'coexistence'));
        $this->assertNull($connection->credentials['two_step_pin'] ?? null);
    }

    public function test_mismatched_phone_under_waba_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/oauth/access_token')) {
                return Http::response(['access_token' => self::TOKEN, 'token_type' => 'bearer'], 200);
            }

            if (str_contains($url, '/123456789012345')) {
                return Http::response([
                    'id' => '123456789012345',
                    'display_phone_number' => '+94 77 000 0000',
                    'verified_name' => 'Shop A',
                    'status' => 'PENDING',
                ], 200);
            }

            if (str_contains($url, '/987654321098765')) {
                return Http::response([
                    'id' => '987654321098765',
                    'name' => 'Other WABA',
                    'phone_numbers' => [
                        'data' => [
                            ['id' => '999999999999999', 'display_phone_number' => '+94 77 111 1111'],
                        ],
                    ],
                ], 200);
            }

            return Http::response(['error' => ['message' => 'unexpected']], 500);
        });

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('embedded_signup');

        $this->assertSame(0, PlatformConnection::query()->where('business_id', $business->id)->count());
    }

    public function test_cross_tenant_cannot_claim_another_business_active_phone_number(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b', 'owner');

        app(PlatformConnectionService::class)->recordConnection($businessA, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'Shop A WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'other-token', 'phone_number_id' => '123456789012345'],
            'outbound_enabled' => true,
        ]);

        $this->fakeSuccessfulEmbeddedSignup();

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload())
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHasErrors('embedded_signup');

        $this->assertSame(0, PlatformConnection::query()->where('business_id', $businessB->id)->count());
        $this->assertSame(
            '123456789012345',
            PlatformConnection::query()->where('business_id', $businessA->id)->value('external_account_id')
        );
    }

    public function test_cross_tenant_cannot_disconnect_foreign_whatsapp_connection(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b', 'owner');

        $foreign = app(PlatformConnectionService::class)->recordConnection($businessB, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '555555555555555',
            'display_name' => 'Foreign WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'foreign-token',
                'waba_id' => '111111111111111',
            ],
            'outbound_enabled' => true,
            'webhook_subscribed' => true,
        ]);

        Http::fake();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.connections.disconnect', $foreign), ['confirm_disconnect' => '1'])
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $foreign->status);
        $this->assertNotNull($foreign->credentials);
        Http::assertNothingSent();
    }

    public function test_disconnect_unsubscribes_whatsapp_webhooks_and_clears_credentials(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'Shop A WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => self::TOKEN,
                'waba_id' => '987654321098765',
                'phone_number_id' => '123456789012345',
            ],
            'provider_metadata' => ['waba_id' => '987654321098765'],
            'outbound_enabled' => true,
            'webhook_subscribed' => true,
        ]);

        Http::fake([
            'graph.facebook.com/*/987654321098765/subscribed_apps*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.disconnect', $connection), ['confirm_disconnect' => '1'])
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHas('success');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/987654321098765/subscribed_apps')
            && $request->method() === 'DELETE');

        $connection->refresh();
        $this->assertSame(PlatformConnectionStatus::Disconnected, $connection->status);
        $this->assertNull($connection->credentials);
        $this->assertFalse($connection->webhook_subscribed);
        $this->assertFalse($connection->outbound_enabled);
    }

    public function test_inactive_membership_cannot_complete_embedded_signup(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');
        BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload())
            ->assertForbidden();
    }

    public function test_client_cannot_submit_business_id_or_access_token(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a', 'owner');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.platforms.whatsapp.embedded-signup'), $this->validPayload([
                'business_id' => $business->id,
                'access_token' => self::TOKEN,
                'app_secret' => self::APP_SECRET,
            ]))
            ->assertSessionHasErrors(['business_id', 'access_token', 'app_secret']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'code' => self::CODE,
            'waba_id' => '987654321098765',
            'phone_number_id' => '123456789012345',
            'event' => 'FINISH',
        ], $overrides);
    }

    private function fakeSuccessfulEmbeddedSignup(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/oauth/access_token')) {
                return Http::response([
                    'access_token' => self::TOKEN,
                    'token_type' => 'bearer',
                ], 200);
            }

            if (str_contains($url, '/subscribed_apps')) {
                return Http::response(['success' => true], 200);
            }

            if (str_contains($url, '/register')) {
                return Http::response(['success' => true], 200);
            }

            if (str_contains($url, '/123456789012345')) {
                return Http::response([
                    'id' => '123456789012345',
                    'display_phone_number' => '+94 77 000 0000',
                    'verified_name' => 'Shop A WA',
                    'status' => 'PENDING',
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
    private function memberWithBusiness(string $name, string $slug, string $role): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, $role);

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
