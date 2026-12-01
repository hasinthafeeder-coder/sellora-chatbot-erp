<?php

namespace Tests\Feature\Integrations;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Services\FeederConnectionService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\Support\ConfiguresSelloraPostgresTestingDatabase;
use Tests\TestCase;

/**
 * Sellora ↔ Feeder Phase 2B client: connect / status / revoke + tenant isolation.
 *
 * Feeder HTTP is mocked. These tests are not live Feeder verification.
 * Falls back to PostgreSQL sellora_testing when pdo_sqlite is unavailable.
 */
class FeederConnectionTest extends TestCase
{
    use ConfiguresSelloraPostgresTestingDatabase;
    use RefreshDatabase;

    private const GRANT = 'igt_1111111111111111111111111111111111111111111111111111111111111111';

    private const SECRET = 'iks_0000000000000000000000000000000000000000000000000000000000000000';

    protected function setUp(): void
    {
        $this->prepareSelloraTestingDatabase();

        parent::setUp();

        config([
            'feeder.base_url' => 'http://feeder.test',
            'feeder.client_id' => 'ic_exampleclient01',
            'feeder.client_secret' => self::SECRET,
            'feeder.expected_environment' => 'test-local',
            'feeder.http_timeout' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreSelloraTestingDatabaseEnv();
    }

    public function test_unauthenticated_users_cannot_view_feeder_page(): void
    {
        $this->get(route('integrations.feeder.show'))
            ->assertRedirect(route('sign-in'));
    }

    public function test_inactive_membership_cannot_connect(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.connect'), ['grant_token' => self::GRANT])
            ->assertForbidden();
    }

    public function test_connect_encrypts_grant_token_and_never_returns_it(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->fakeSuccessfulFeederApis($business);

        $response = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.connect'), ['grant_token' => self::GRANT]);

        $response->assertRedirect(route('integrations.feeder.show'));
        $response->assertSessionHas('success');
        $this->assertStringNotContainsString(self::GRANT, (string) session('success'));

        $connection = FeederConnection::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($connection);
        $this->assertSame(FeederConnectionStatus::Connected, $connection->status);
        $this->assertSame(self::GRANT, $connection->grant_token);
        $this->assertSame('ABC123XYZ0', $connection->feeder_company_uuid);
        $this->assertSame(FeederConnectionService::externalTenantIdFor($business), $connection->external_tenant_id);
        $this->assertSame('requires_review', $connection->last_eligibility_status);
        $this->assertContains('PACKAGE_ENTITLEMENT_UNAVAILABLE', $connection->last_eligibility_reason_codes);

        $raw = $connection->getAttributes()['grant_token'] ?? '';
        $this->assertNotSame(self::GRANT, $raw);
        $this->assertSame(self::GRANT, Crypt::decryptString($raw));

        $page = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('integrations.feeder.show'));

        $page->assertOk();
        $page->assertSee('Connected', false);
        $page->assertSee('requires_review', false);
        $page->assertSee('PACKAGE_ENTITLEMENT_UNAVAILABLE', false);
        $page->assertSee('does not activate a commercial package', false);
        $page->assertDontSee(self::GRANT, false);
        $page->assertDontSee(self::SECRET, false);
    }

    public function test_tenant_isolation_blocks_cross_business_access_to_stored_connection(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->fakeSuccessfulFeederApis($businessA);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('integrations.feeder.connect'), ['grant_token' => self::GRANT])
            ->assertRedirect();

        $this->assertDatabaseHas('feeder_connections', [
            'business_id' => $businessA->id,
            'status' => FeederConnectionStatus::Connected->value,
        ]);

        $pageB = $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('integrations.feeder.show'));

        $pageB->assertOk();
        $pageB->assertSee('Not connected', false);
        $pageB->assertDontSee('ABC123XYZ0', false);
        $pageB->assertDontSee(self::GRANT, false);
    }

    public function test_rejects_grant_bound_to_another_sellora_business(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Http::fake([
            'http://feeder.test/api/integration/v1/grants/current' => Http::response([
                'data' => $this->grantData($business, externalTenantId: 'sellora:business:999'),
            ], 200),
            'http://feeder.test/api/integration/v1/company' => Http::response([
                'data' => $this->companyData(),
            ], 200),
            'http://feeder.test/api/integration/v1/eligibility' => Http::response([
                'data' => $this->eligibilityData(),
            ], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.connect'), ['grant_token' => self::GRANT])
            ->assertRedirect(route('integrations.feeder.show'))
            ->assertSessionHasErrors('grant_token');

        $this->assertDatabaseCount('feeder_connections', 0);
    }

    public function test_eligibility_requires_review_does_not_imply_package_activation(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->fakeSuccessfulFeederApis($business);

        app(FeederConnectionService::class)->connect($business, self::GRANT);

        $status = app(FeederConnectionService::class)->status($business, refreshRemote: false);

        $this->assertTrue($status['connection']['technically_connected']);
        $this->assertSame('requires_review', $status['eligibility']['status']);
        $this->assertFalse($status['eligibility']['package_activated']);
        $this->assertFalse($status['eligibility']['commercially_eligible']);
        $this->assertTrue($status['eligibility']['requires_human_review']);
        $this->assertContains('PACKAGE_ENTITLEMENT_UNAVAILABLE', $status['eligibility']['reason_codes']);
    }

    public function test_revoke_calls_feeder_and_marks_local_connection_revoked(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->fakeSuccessfulFeederApis($business);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.connect'), ['grant_token' => self::GRANT])
            ->assertRedirect();

        Http::fake([
            'http://feeder.test/api/integration/v1/grants/revoke' => Http::response([
                'data' => array_merge($this->grantData($business), [
                    'status' => 'revoked',
                    'revoked_at' => now()->utc()->toIso8601String(),
                ]),
            ], 200),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.revoke'), ['reason' => 'tenant offboard'])
            ->assertRedirect(route('integrations.feeder.show'))
            ->assertSessionHas('success');

        $connection = FeederConnection::query()->where('business_id', $business->id)->first();
        $this->assertSame(FeederConnectionStatus::Revoked, $connection->status);
        $this->assertNotNull($connection->revoked_at);
        $this->assertSame('tenant offboard', $connection->revocation_reason);

        Http::assertSent(function ($request) {
            return $request->url() === 'http://feeder.test/api/integration/v1/grants/revoke'
                && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
                && $request->hasHeader('X-Feeder-Client-Id', 'ic_exampleclient01')
                && $request->hasHeader('X-Feeder-Grant', self::GRANT)
                && $request->hasHeader('X-Feeder-Signature')
                && $request->hasHeader('X-Feeder-Nonce')
                && $request->hasHeader('X-Feeder-Timestamp');
        });
    }

    public function test_signed_requests_use_raw_secret_for_bearer_and_hmac(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Http::fake(function ($request) use ($business) {
            $auth = $request->header('Authorization')[0] ?? '';
            $this->assertSame('Bearer '.self::SECRET, $auth);

            $timestamp = $request->header('X-Feeder-Timestamp')[0] ?? '';
            $nonce = $request->header('X-Feeder-Nonce')[0] ?? '';
            $signature = $request->header('X-Feeder-Signature')[0] ?? '';
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '/';
            $body = $request->body();

            $canonical = implode("\n", [
                $timestamp,
                $nonce,
                strtoupper($request->method()),
                $path,
                hash('sha256', $body),
            ]);
            $expected = hash_hmac('sha256', $canonical, self::SECRET);
            $this->assertTrue(hash_equals($expected, $signature));

            if (str_ends_with($path, '/grants/current')) {
                return Http::response(['data' => $this->grantData($business)], 200);
            }
            if (str_ends_with($path, '/company')) {
                return Http::response(['data' => $this->companyData()], 200);
            }
            if (str_ends_with($path, '/eligibility')) {
                return Http::response(['data' => $this->eligibilityData()], 200);
            }

            return Http::response(['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'unexpected']], 500);
        });

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('integrations.feeder.connect'), ['grant_token' => self::GRANT])
            ->assertRedirect(route('integrations.feeder.show'))
            ->assertSessionHas('success');
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = Business::query()->create([
            'name' => $name,
            'slug' => $slug,
            'currency' => 'LKR',
            'timezone' => 'Asia/Colombo',
            'is_active' => true,
        ]);

        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        return [$user, $business];
    }

    /**
     * @return array<string, mixed>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }

    private function fakeSuccessfulFeederApis(Business $business): void
    {
        Http::fake([
            'http://feeder.test/api/integration/v1/grants/current' => Http::response([
                'data' => $this->grantData($business),
                'meta' => ['request_id' => 'req_test'],
            ], 200),
            'http://feeder.test/api/integration/v1/company' => Http::response([
                'data' => $this->companyData(),
                'meta' => ['request_id' => 'req_test'],
            ], 200),
            'http://feeder.test/api/integration/v1/eligibility' => Http::response([
                'data' => $this->eligibilityData(),
                'meta' => ['request_id' => 'req_test'],
            ], 200),
            'http://feeder.test/api/integration/v1/grants/revoke' => Http::response([
                'data' => array_merge($this->grantData($business), [
                    'status' => 'revoked',
                    'revoked_at' => now()->utc()->toIso8601String(),
                ]),
            ], 200),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function grantData(Business $business, ?string $externalTenantId = null): array
    {
        return [
            'grant_uuid' => 'ig_testrgrant01',
            'status' => 'active',
            'scopes' => ['business:read', 'eligibility:read', 'grant:read', 'grant:revoke'],
            'company_uuid' => 'ABC123XYZ0',
            'environment_namespace' => 'test-local',
            'authorized_at' => now()->utc()->toIso8601String(),
            'expires_at' => null,
            'revoked_at' => null,
            'external_tenant_id' => $externalTenantId ?? FeederConnectionService::externalTenantIdFor($business),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function companyData(): array
    {
        return [
            'environment_namespace' => 'test-local',
            'company_uuid' => 'ABC123XYZ0',
            'external_business_id' => 'test-local:ABC123XYZ0',
            'name' => 'Example Reseller LLC',
            'status' => 'ACTIVE',
            'portal' => 'RESELLER',
            'email' => 'ops@example.com',
            'phone' => '+10000000000',
            'customer_care_phone' => '+10000000001',
            'address' => '123 Example Street',
            'markets' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function eligibilityData(): array
    {
        return [
            'provider' => 'sellora',
            'status' => 'requires_review',
            'reason_codes' => ['PACKAGE_ENTITLEMENT_UNAVAILABLE'],
            'evaluated_at' => now()->utc()->toIso8601String(),
            'environment_namespace' => 'test-local',
            'company_uuid' => 'ABC123XYZ0',
            'hints' => [
                'package_entitlement' => 'unavailable',
                'connection_state' => 'connected',
            ],
        ];
    }
}
