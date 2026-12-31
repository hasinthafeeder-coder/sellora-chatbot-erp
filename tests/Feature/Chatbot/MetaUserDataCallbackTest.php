<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\MetaDataDeletionRequest;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Meta deauthorize and data-deletion callbacks.
 *
 * Callbacks match stored Meta app-scoped user IDs only. Tenant A must not
 * lose a connection when tenant B's Meta user is deauthorized or deleted.
 */
class MetaUserDataCallbackTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => self::SECRET,
        ]);
    }

    public function test_invalid_signature_is_rejected_and_does_not_disconnect(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->oauthConnection($business, 'page-a', 'meta-user-a', 'token-a');

        $this->post(route('integrations.meta.deauthorize'), [
            'signed_request' => $this->sign(['algorithm' => 'HMAC-SHA256', 'user_id' => 'meta-user-a'], 'wrong-secret'),
        ])->assertForbidden();

        $this->post(route('integrations.meta.data-deletion'), [
            'signed_request' => 'not-a-signed-request',
        ])->assertForbidden();

        $connection->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $connection->status);
        $this->assertSame('token-a', $connection->credentials['page_access_token']);
        $this->assertSame(0, MetaDataDeletionRequest::query()->count());
    }

    public function test_deauthorize_clears_matching_connection_only(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $connectionA = $this->oauthConnection($businessA, 'page-a', 'meta-user-a', 'token-a');
        $connectionB = $this->oauthConnection($businessB, 'page-b', 'meta-user-b', 'token-b');

        $this->post(route('integrations.meta.deauthorize'), [
            'signed_request' => $this->sign(['algorithm' => 'HMAC-SHA256', 'user_id' => 'meta-user-a']),
        ])->assertOk()->assertSee('OK');

        $connectionA->refresh();
        $connectionB->refresh();

        $this->assertSame(PlatformConnectionStatus::Disconnected, $connectionA->status);
        $this->assertNull($connectionA->credentials);
        $this->assertSame(PlatformConnectionStatus::Connected, $connectionB->status);
        $this->assertSame('token-b', $connectionB->credentials['page_access_token']);
        $this->assertSame((int) $businessB->id, (int) $connectionB->business_id);
    }

    public function test_data_deletion_returns_status_url_and_does_not_touch_other_tenant(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $connectionA = $this->oauthConnection($businessA, 'page-a', 'meta-user-a', 'token-a');
        $connectionB = $this->oauthConnection($businessB, 'page-b', 'meta-user-b', 'token-b');

        PlatformOAuthPendingSelection::query()->create([
            'selection_token' => (string) \Illuminate\Support\Str::uuid(),
            'business_id' => $businessA->id,
            'user_id' => $userA->id,
            'meta_user_id' => 'meta-user-a',
            'platform' => PlatformIdentifier::FacebookMessenger,
            'assets' => ['pages' => [['id' => 'page-a', 'access_token' => 'pending-token-a']], 'meta_user_id' => 'meta-user-a'],
            'expires_at' => now()->addMinutes(10),
        ]);

        $response = $this->post(route('integrations.meta.data-deletion'), [
            'signed_request' => $this->sign(['algorithm' => 'HMAC-SHA256', 'user_id' => 'meta-user-a']),
        ]);

        $response->assertOk()
            ->assertJsonStructure(['url', 'confirmation_code']);

        $code = (string) $response->json('confirmation_code');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]+$/', $code);
        $this->assertSame(route('integrations.meta.data-deletion.status', $code), $response->json('url'));

        $connectionA->refresh();
        $connectionB->refresh();
        $this->assertSame(PlatformConnectionStatus::Disconnected, $connectionA->status);
        $this->assertNull($connectionA->credentials);
        $this->assertSame(PlatformConnectionStatus::Connected, $connectionB->status);
        $this->assertSame('token-b', $connectionB->credentials['page_access_token']);

        $pending = PlatformOAuthPendingSelection::query()->where('business_id', $businessA->id)->first();
        $this->assertNotNull($pending?->consumed_at);
        $this->assertSame([], $pending->assets);

        $this->get($response->json('url'))
            ->assertOk()
            ->assertSee($code, false)
            ->assertSee('historical transactions remain understandable', false)
            ->assertDontSee('token-a', false)
            ->assertDontSee('token-b', false)
            ->assertDontSee('meta-user-a', false)
            ->assertDontSee('Shop A', false)
            ->assertDontSee('Shop B', false);
    }

    public function test_unknown_meta_user_still_returns_confirmation(): void
    {
        $response = $this->post(route('integrations.meta.data-deletion'), [
            'signed_request' => $this->sign(['algorithm' => 'HMAC-SHA256', 'user_id' => 'unknown-user']),
        ]);

        $response->assertOk()->assertJsonStructure(['url', 'confirmation_code']);

        $this->get($response->json('url'))
            ->assertOk()
            ->assertSee('No Facebook Login connection data matching this request was found', false);
    }

    public function test_status_page_is_public_and_unknown_code_is_not_found(): void
    {
        $this->get(route('integrations.meta.data-deletion.status', 'DOESNOTEXIST12'))
            ->assertNotFound();
    }

    public function test_manual_connection_without_meta_user_id_is_not_cleared_by_unrelated_callback(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $manual = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-manual',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'manual-token'],
        ]);

        $this->post(route('integrations.meta.deauthorize'), [
            'signed_request' => $this->sign(['algorithm' => 'HMAC-SHA256', 'user_id' => 'meta-user-a']),
        ])->assertOk();

        $manual->refresh();
        $this->assertSame(PlatformConnectionStatus::Connected, $manual->status);
        $this->assertSame('manual-token', $manual->credentials['access_token']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload, string $secret = self::SECRET): string
    {
        $encodedPayload = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encodedPayload, $secret, true);

        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=').'.'.$encodedPayload;
    }

    private function oauthConnection(
        Business $business,
        string $pageId,
        string $metaUserId,
        string $token,
    ): PlatformConnection {
        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => $pageId,
            'meta_user_id' => $metaUserId,
            'display_name' => $pageId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => $token, 'access_token' => $token],
        ]);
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
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        $this->assertTrue(
            BusinessMembership::query()
                ->where('business_id', $business->id)
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->exists()
        );

        return [$user, $business];
    }
}
