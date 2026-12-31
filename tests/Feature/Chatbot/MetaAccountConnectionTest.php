<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\OAuthStateService;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use App\Domain\Chatbot\Models\PlatformOAuthState;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Meta OAuth / Page / Instagram account connection — local mocked Graph only.
 */
class MetaAccountConnectionTest extends TestCase
{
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
            'meta.messenger_oauth_enabled' => true,
            'meta.instagram_oauth_enabled' => true,
        ]);
    }

    public function test_staff_without_membership_cannot_start_oauth(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.meta.oauth.start', 'facebook_messenger'))
            ->assertForbidden();
    }

    public function test_cross_tenant_cannot_disconnect_or_verify_foreign_connection(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $foreign = app(PlatformConnectionService::class)->recordConnection($businessB, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-foreign',
            'display_name' => 'Foreign Page',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'foreign-secret'],
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.connections.disconnect', $foreign), ['confirm_disconnect' => '1'])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.connections.verify', $foreign))
            ->assertForbidden();

        $this->assertSame(PlatformConnectionStatus::Connected, $foreign->fresh()->status);
        $this->assertSame('foreign-secret', $foreign->fresh()->credentials['page_access_token']);
    }

    public function test_missing_meta_credentials_keeps_messenger_setup_required(): void
    {
        config([
            'meta.app_id' => '',
            'meta.app_secret' => '',
            'meta.oauth_redirect_uri' => '',
            'meta.oauth_live_enabled' => false,
            'meta.messenger_oauth_enabled' => false,
        ]);

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertOk()
            ->assertSee('Setup required', false)
            ->assertDontSee('Connect with Meta', false)
            ->assertDontSee('Connected and verified', false);
    }

    public function test_oauth_callback_rejects_expired_and_tenant_mismatched_state(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $otherBusiness] = $this->memberWithBusiness('Shop B', 'shop-b');

        $expired = PlatformOAuthState::query()->create([
            'state' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'platform' => PlatformIdentifier::FacebookMessenger,
            'expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $expired->state,
                'code' => 'code-1',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('oauth');

        $foreignState = app(OAuthStateService::class)->issue(
            $otherBusiness,
            $user,
            PlatformIdentifier::FacebookMessenger
        );

        // User is in business A session; state belongs to business B — consume still
        // binds to state.business_id, but start requires membership. Callback uses state tenant.
        Http::fake();
        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $foreignState->state,
                'code' => 'code-2',
            ]));

        // No connection created on business A from foreign state completion without HTTP success.
        $this->assertSame(0, PlatformConnection::query()->where('business_id', $business->id)->count());
    }

    public function test_oauth_denial_is_surfaced_honestly(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'error' => 'access_denied',
                'error_description' => 'User cancelled',
                'state' => 'unused',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('oauth');
    }

    public function test_messenger_oauth_single_page_binds_without_exposing_token(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::FacebookMessenger);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-user-secret',
                'token_type' => 'bearer',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-1'], 200),
            'graph.facebook.com/*/me/accounts*' => Http::response([
                'data' => [[
                    'id' => 'page-100',
                    'name' => 'Sellora Page',
                    'category' => 'Shopping',
                    'access_token' => 'EAAG-page-secret',
                    'tasks' => ['MANAGE', 'MESSAGING'],
                ]],
            ], 200),
            'graph.facebook.com/*/page-100*' => Http::response([
                'id' => 'page-100',
                'name' => 'Sellora Page',
            ], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-messenger',
            ]))
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertSessionHas('success')
            ->assertSessionMissing('errors');

        $connection = PlatformConnection::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($connection);
        $this->assertSame('page-100', $connection->external_account_id);
        $this->assertSame('meta-user-1', $connection->meta_user_id);
        $this->assertSame(PlatformConnectionStatus::Connected, $connection->status);
        $this->assertSame('EAAG-page-secret', $connection->credentials['page_access_token']);
        $this->assertTrue($connection->webhook_subscribed);
        $this->assertNull($connection->token_expires_at);
        $this->assertSame('assets_validated', $connection->verification_status);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'grant_type=fb_exchange_token'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/page-100/subscribed_apps'));

        $raw = DB::table('platform_connections')->where('id', $connection->id)->value('credentials');
        $this->assertNotSame('EAAG-page-secret', $raw);
        $this->assertNotEmpty($raw);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertOk()
            ->assertSee('Sellora Page', false)
            ->assertDontSee('EAAG-page-secret', false)
            ->assertDontSee('EAAG-user-secret', false)
            ->assertDontSee('test-app-secret', false);
    }

    public function test_messenger_multi_page_requires_selection_before_connected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::FacebookMessenger);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-user-secret',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-1'], 200),
            'graph.facebook.com/*/me/accounts*' => Http::response([
                'data' => [
                    [
                        'id' => 'page-1',
                        'name' => 'Page One',
                        'access_token' => 'token-1',
                    ],
                    [
                        'id' => 'page-2',
                        'name' => 'Page Two',
                        'access_token' => 'token-2',
                    ],
                ],
            ], 200),
            'graph.facebook.com/*/page-2*' => Http::response([
                'id' => 'page-2',
                'name' => 'Page Two',
            ], 200),
        ]);

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-multi',
            ]));

        $this->assertSame(0, PlatformConnection::query()->count());
        $pending = PlatformOAuthPendingSelection::query()->first();
        $this->assertNotNull($pending);

        $response->assertRedirect(route('integrations.meta.oauth.select', [
            'platform' => 'facebook_messenger',
            'selection' => $pending->selection_token,
        ]));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.select', [
                'platform' => 'facebook_messenger',
                'selection' => $pending->selection_token,
            ]))
            ->assertOk()
            ->assertSee('Page One', false)
            ->assertSee('Page Two', false)
            ->assertDontSee('token-1', false)
            ->assertDontSee('token-2', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.meta.oauth.select.submit', 'facebook_messenger'), [
                'selection_token' => $pending->selection_token,
                'page_id' => 'page-2',
            ])
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'));

        $connection = PlatformConnection::query()->first();
        $this->assertNotNull($connection);
        $this->assertSame('page-2', $connection->external_account_id);
        $this->assertSame('token-2', $connection->credentials['page_access_token']);
        $this->assertTrue($connection->webhook_subscribed);
    }

    public function test_whatsapp_multi_phone_requires_selection_before_connected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::WhatsappBusiness);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-wa-user-secret',
                'token_type' => 'bearer',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-wa'], 200),
            'graph.facebook.com/*/me/businesses*' => Http::response([
                'data' => [[
                    'id' => 'biz-1',
                    'owned_whatsapp_business_accounts' => [
                        'data' => [[
                            'id' => 'waba-1',
                            'name' => 'WABA One',
                            'phone_numbers' => [
                                'data' => [
                                    [
                                        'id' => 'phone-wa-1',
                                        'display_phone_number' => '+94771111111',
                                        'verified_name' => 'WA Phone One',
                                    ],
                                    [
                                        'id' => 'phone-wa-2',
                                        'display_phone_number' => '+94772222222',
                                        'verified_name' => 'WA Phone Two',
                                    ],
                                ],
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
                'code' => 'auth-code-wa-multi',
            ]));

        $this->assertSame(0, PlatformConnection::query()->count());
        $pending = PlatformOAuthPendingSelection::query()->first();
        $this->assertNotNull($pending);
        $this->assertSame(PlatformIdentifier::WhatsappBusiness, $pending->platform);

        $response->assertRedirect(route('integrations.meta.oauth.select', [
            'platform' => 'whatsapp_business',
            'selection' => $pending->selection_token,
        ]));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.select', [
                'platform' => 'whatsapp_business',
                'selection' => $pending->selection_token,
            ]))
            ->assertOk()
            ->assertSee('WA Phone One', false)
            ->assertSee('WA Phone Two', false)
            ->assertDontSee('EAAG-wa-user-secret', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.meta.oauth.select.submit', 'whatsapp_business'), [
                'selection_token' => $pending->selection_token,
                'phone_number_id' => 'phone-wa-2',
            ])
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'));

        $connection = PlatformConnection::query()->first();
        $this->assertNotNull($connection);
        $this->assertSame('phone-wa-2', $connection->external_account_id);
        $this->assertSame('WA Phone Two', $connection->display_name);
        $this->assertSame('EAAG-wa-user-secret', $connection->credentials['access_token']);
        $this->assertSame('phone-wa-2', $connection->credentials['phone_number_id']);
    }

    public function test_instagram_oauth_binds_professional_account_id(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::Instagram);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-user-secret',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-ig'], 200),
            'graph.facebook.com/*/me/accounts*' => Http::response([
                'data' => [[
                    'id' => 'page-ig',
                    'name' => 'IG Page',
                    'access_token' => 'EAAG-page-secret',
                    'instagram_business_account' => [
                        'id' => 'ig-biz-99',
                        'username' => 'sellora_shop',
                    ],
                ]],
            ], 200),
            'graph.facebook.com/*/ig-biz-99*' => Http::response([
                'id' => 'ig-biz-99',
                'username' => 'sellora_shop',
                'name' => 'Sellora Shop',
            ], 200),
            'graph.facebook.com/*/page-ig/subscribed_apps*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-ig',
            ]))
            ->assertRedirect(route('chatbot.platforms.setup', 'instagram'));

        $connection = PlatformConnection::query()->first();
        $this->assertNotNull($connection);
        $this->assertSame(PlatformIdentifier::Instagram, $connection->platform);
        $this->assertSame('ig-biz-99', $connection->external_account_id);
        $this->assertSame('@sellora_shop', $connection->display_name);
        $this->assertSame('page-ig', $connection->credentials['page_id']);
        $this->assertTrue($connection->webhook_subscribed);
        $this->assertTrue((bool) data_get($connection->provider_metadata, 'messaging_ready'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/page-ig/subscribed_apps'));
    }

    public function test_existing_whatsapp_connection_preserved_when_oauth_connects_different_phone(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $existing = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-existing',
            'display_name' => 'Existing WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'keep-me-token', 'phone_number_id' => 'phone-existing'],
            'outbound_enabled' => true,
            'webhook_subscribed' => true,
        ]);

        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::WhatsappBusiness);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-new',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-wa-2'], 200),
            'graph.facebook.com/*/me/businesses*' => Http::response([
                'data' => [[
                    'id' => 'biz-1',
                    'owned_whatsapp_business_accounts' => [
                        'data' => [[
                            'id' => 'waba-1',
                            'phone_numbers' => [
                                'data' => [[
                                    'id' => 'phone-other',
                                    'display_phone_number' => '+94771111111',
                                    'verified_name' => 'Other',
                                ]],
                            ],
                        ]],
                    ],
                ]],
            ], 200),
            'graph.facebook.com/*/waba-1/subscribed_apps*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-second-phone',
            ]))
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'));

        $existing->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $existing->status);
        $this->assertSame('keep-me-token', $existing->credentials['access_token']);
        $this->assertSame(2, PlatformConnection::query()->where('business_id', $business->id)->count());
        $this->assertDatabaseHas('platform_connections', [
            'business_id' => $business->id,
            'external_account_id' => 'phone-other',
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
        ]);
    }

    public function test_failed_verify_does_not_destroy_working_connection(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-ok',
            'display_name' => 'Working Page',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'still-valid-locally'],
            'outbound_enabled' => true,
            'verification_status' => 'assets_validated',
        ]);

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'error' => ['message' => 'Invalid OAuth access token', 'code' => 190],
            ], 401),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.verify', $connection))
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertSessionHasErrors('connection');

        $connection->refresh();
        $this->assertSame('still-valid-locally', $connection->credentials['page_access_token']);
        $this->assertNotNull($connection->credentials);
        $this->assertSame('token_revoked', $connection->last_error_category);
        $this->assertSame(PlatformConnectionStatus::Expired, $connection->status);
    }

    public function test_successful_verify_does_not_send_messages(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => '123456789012345',
            'display_name' => 'WA',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'wa-token',
                'phone_number_id' => '123456789012345',
            ],
            'outbound_enabled' => true,
        ]);

        Http::fake([
            'graph.facebook.com/*/123456789012345*' => Http::response([
                'id' => '123456789012345',
                'display_phone_number' => '+94770000000',
                'verified_name' => 'WA',
            ], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.verify', $connection))
            ->assertRedirect(route('chatbot.platforms.setup', 'whatsapp_business'))
            ->assertSessionHas('success');

        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/messages'));

        $connection->refresh();
        $this->assertSame('assets_validated', $connection->verification_status);
        $this->assertNotNull($connection->last_verified_at);
    }

    public function test_disconnect_requires_confirmation_and_clears_credentials(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-disc',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'disc-secret'],
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.disconnect', $connection))
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'))
            ->assertSessionHasErrors('connection');

        $this->assertSame(PlatformConnectionStatus::Connected, $connection->fresh()->status);

        Http::fake([
            'graph.facebook.com/*/page-disc/subscribed_apps*' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.disconnect', $connection), [
                'confirm_disconnect' => '1',
            ])
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'));

        $connection->refresh();
        $this->assertSame(PlatformConnectionStatus::Disconnected, $connection->status);
        $this->assertNull($connection->credentials);
        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), '/page-disc/subscribed_apps'));
    }

    public function test_credentials_are_encrypted_at_rest(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-enc',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'plaintext-should-encrypt'],
        ]);

        $raw = DB::table('platform_connections')->where('id', $connection->id)->value('credentials');
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('plaintext-should-encrypt', $raw);

        $decoded = Crypt::decryptString($raw);
        $this->assertStringContainsString('plaintext-should-encrypt', $decoded);
        $this->assertSame('plaintext-should-encrypt', $connection->fresh()->credentials['page_access_token']);
    }

    public function test_provider_api_error_on_callback_does_not_create_connection(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::FacebookMessenger);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'error' => ['message' => 'Invalid code', 'code' => 100],
            ], 400),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'bad-code',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('oauth');

        $this->assertSame(0, PlatformConnection::query()->count());
    }

    public function test_logs_do_not_receive_tokens_from_oauth_callback_path(): void
    {
        Log::spy();

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $state = app(OAuthStateService::class)->issue($business, $user, PlatformIdentifier::FacebookMessenger);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-should-not-log',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-log'], 200),
            'graph.facebook.com/*/me/accounts*' => Http::response([
                'data' => [[
                    'id' => 'page-log',
                    'name' => 'Log Page',
                    'access_token' => 'EAAG-page-should-not-log',
                ]],
            ], 200),
            'graph.facebook.com/*/page-log*' => Http::response([
                'id' => 'page-log',
                'name' => 'Log Page',
            ], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-log',
            ]))
            ->assertRedirect();

        Log::shouldNotHaveReceived('info', function ($message, $context = []) {
            $blob = $message.json_encode($context);

            return str_contains($blob, 'EAAG-should-not-log')
                || str_contains($blob, 'EAAG-page-should-not-log')
                || str_contains($blob, 'auth-code-log')
                || str_contains($blob, 'test-app-secret');
        });
    }

    public function test_tenant_cannot_bind_a_page_already_connected_to_another_business(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-page');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-page');

        app(PlatformConnectionService::class)->recordConnection($businessA, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-shared',
            'display_name' => 'Shared Page',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'token-a', 'page_id' => 'page-shared'],
        ]);

        $state = app(OAuthStateService::class)->issue($businessB, $userB, PlatformIdentifier::FacebookMessenger);

        Http::fake([
            'graph.facebook.com/*/oauth/access_token*' => Http::response([
                'access_token' => 'EAAG-user-b',
                'expires_in' => 3600,
            ], 200),
            'graph.facebook.com/*/me?*' => Http::response(['id' => 'meta-user-b'], 200),
            'graph.facebook.com/*/me/accounts*' => Http::response([
                'data' => [[
                    'id' => 'page-shared',
                    'name' => 'Shared Page',
                    'access_token' => 'EAAG-page-b',
                ]],
            ], 200),
            'graph.facebook.com/*/page-shared*' => Http::response([
                'id' => 'page-shared',
                'name' => 'Shared Page',
            ], 200),
        ]);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('integrations.meta.oauth.callback', [
                'state' => $state->state,
                'code' => 'auth-code-claim',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('oauth');

        $this->assertSame(1, PlatformConnection::query()->where('external_account_id', 'page-shared')->count());
        $this->assertSame(0, PlatformConnection::query()->where('business_id', $businessB->id)->count());
        $this->assertSame('token-a', PlatformConnection::query()->where('business_id', $businessA->id)->first()?->credentials['page_access_token']);
    }

    public function test_disconnecting_messenger_keeps_page_subscription_when_instagram_still_uses_it(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-keep');

        $messenger = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-keep',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'page-token', 'page_id' => 'page-keep'],
            'provider_metadata' => ['page_id' => 'page-keep'],
            'webhook_subscribed' => true,
        ]);

        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::Instagram,
            'external_account_id' => 'ig-keep',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'page-token', 'page_id' => 'page-keep'],
            'provider_metadata' => ['page_id' => 'page-keep'],
            'webhook_subscribed' => true,
        ]);

        Http::fake();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.connections.disconnect', $messenger), [
                'confirm_disconnect' => '1',
            ])
            ->assertRedirect(route('chatbot.platforms.setup', 'facebook_messenger'));

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), '/page-keep/subscribed_apps'));
        $this->assertSame(PlatformConnectionStatus::Disconnected, $messenger->fresh()->status);
        $this->assertSame(PlatformConnectionStatus::Connected, PlatformConnection::query()->where('external_account_id', 'ig-keep')->first()?->status);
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
        return BusinessMembership::query()->create([
            'user_id' => $user->id,
            'business_id' => $business->id,
            'role' => self::TEST_ROLE,
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function businessSession(Business $business): array
    {
        return ['current_business_id' => $business->id];
    }
}
