<?php

namespace Tests\Feature\Integrations;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Services\SalesContextService;
use App\Domain\Integrations\Feeder\Client\FeederIntegrationClient;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Services\FeederCatalogService;
use App\Domain\Integrations\Feeder\Services\FeederConnectionService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\ConfiguresSelloraPostgresTestingDatabase;
use Tests\TestCase;

class FeederCatalogClientTest extends TestCase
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
            'feeder.catalog_cache_ttl_seconds' => 60,
            'cache.default' => 'array',
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreSelloraTestingDatabaseEnv();
    }

    public function test_catalog_list_validates_schema_and_signs_request(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->connectBusiness($business);

        Http::fake([
            'http://feeder.test/api/integration/v1/products*' => function ($request) {
                $this->assertSame('Bearer '.self::SECRET, $request->header('Authorization')[0] ?? null);
                $this->assertSame(self::GRANT, $request->header('X-Feeder-Grant')[0] ?? null);
                $this->assertNotEmpty($request->header('X-Feeder-Signature')[0] ?? null);

                return Http::response($this->catalogPageResponse([
                    $this->feederProduct('prod-1', 'Feeder Dress', 1999.5),
                ]), 200);
            },
        ]);

        $result = app(FeederCatalogService::class)->listForBusiness($business, [
            'page' => 1,
            'per_page' => 25,
        ]);

        $this->assertSame(FeederCatalogService::CACHE_STATUS_FRESH, $result['status']);
        $this->assertCount(1, $result['products']);
        $this->assertSame('prod-1', $result['products'][0]['product_uuid']);
        $this->assertSame(1999.5, $result['products'][0]['variants'][0]['customer_unit_price']);
        $this->assertFalse($result['from_cache']);
    }

    public function test_cache_is_isolated_by_business_and_flushed_on_revoke(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $this->connectBusiness($businessA, companyUuid: 'COAAA11111');
        $this->connectBusiness($businessB, companyUuid: 'COBBB22222', grant: 'igt_2222222222222222222222222222222222222222222222222222222222222222');

        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            if (! str_contains($path, '/products')) {
                return Http::response(['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'unexpected']], 500);
            }

            $grant = $request->header('X-Feeder-Grant')[0] ?? '';
            if ($grant === self::GRANT) {
                return Http::response($this->catalogPageResponse([
                    $this->feederProduct('a-only', 'A Product', 100),
                ]), 200);
            }

            return Http::response($this->catalogPageResponse([
                $this->feederProduct('b-only', 'B Product', 200),
            ]), 200);
        });

        $catalog = app(FeederCatalogService::class);
        $a1 = $catalog->listForBusiness($businessA);
        $b1 = $catalog->listForBusiness($businessB);
        $this->assertSame('a-only', $a1['products'][0]['product_uuid']);
        $this->assertSame('b-only', $b1['products'][0]['product_uuid']);

        // Second calls should hit cache (no additional HTTP required for assertion of from_cache).
        $a2 = $catalog->listForBusiness($businessA);
        $this->assertTrue($a2['from_cache']);
        $this->assertSame(FeederCatalogService::CACHE_STATUS_CACHED, $a2['status']);
        $this->assertSame('a-only', $a2['products'][0]['product_uuid']);

        // Simulate disconnect/revoke: flush tenant A cache and mark connection revoked locally.
        $connectionA = FeederConnection::query()->where('business_id', $businessA->id)->firstOrFail();
        $catalog->forgetForBusiness($businessA, $connectionA);
        $connectionA->forceFill([
            'status' => FeederConnectionStatus::Revoked,
            'revoked_at' => now(),
            'revocation_reason' => 'test_revoke',
        ])->save();

        $after = $catalog->listForBusiness($businessA);
        $this->assertSame(FeederCatalogService::CACHE_STATUS_DISCONNECTED, $after['status']);
        $this->assertSame([], $after['products']);

        $bStill = $catalog->listForBusiness($businessB);
        $this->assertTrue($bStill['from_cache'] || $bStill['status'] === FeederCatalogService::CACHE_STATUS_FRESH);
        $this->assertSame('b-only', $bStill['products'][0]['product_uuid']);
        $this->assertNotSame('a-only', $bStill['products'][0]['product_uuid']);
    }

    public function test_revoked_remote_grant_marks_unavailable_and_does_not_fabricate_products(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->connectBusiness($business);

        Http::fake([
            'http://feeder.test/api/integration/v1/products*' => Http::response([
                'error' => [
                    'code' => 'GRANT_REVOKED',
                    'message' => 'The authorization grant is no longer active.',
                    'details' => (object) [],
                ],
                'meta' => ['request_id' => 'req_x'],
            ], 403),
        ]);

        $result = app(FeederCatalogService::class)->listForBusiness($business);
        $this->assertSame(FeederCatalogService::CACHE_STATUS_UNAVAILABLE, $result['status']);
        $this->assertSame([], $result['products']);
        $this->assertNotNull($result['error']);

        $connection = FeederConnection::query()->where('business_id', $business->id)->first();
        $this->assertSame(FeederConnectionStatus::Revoked, $connection->status);
    }

    public function test_timeout_and_malformed_responses_are_safe(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->connectBusiness($business);

        Http::fake([
            'http://feeder.test/api/integration/v1/products*' => Http::response([
                'data' => ['not_products' => []],
                'meta' => [],
            ], 200),
        ]);

        $result = app(FeederCatalogService::class)->listForBusiness($business);
        $this->assertSame(FeederCatalogService::CACHE_STATUS_UNAVAILABLE, $result['status']);
        $this->assertSame([], $result['products']);

        Http::fake([
            'http://feeder.test/api/integration/v1/products*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('timed out');
            },
        ]);

        Cache::flush();
        $timeout = app(FeederCatalogService::class)->listForBusiness($business);
        $this->assertSame(FeederCatalogService::CACHE_STATUS_UNAVAILABLE, $timeout['status']);
        $this->assertSame([], $timeout['products']);
    }

    public function test_chatbot_context_uses_only_verified_feeder_catalog_data(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->connectBusiness($business);

        $feederDown = false;
        Http::fake(function () use (&$feederDown) {
            if ($feederDown) {
                return Http::response([
                    'error' => ['code' => 'NOT_READY', 'message' => 'down', 'details' => (object) []],
                ], 503);
            }

            return Http::response($this->catalogPageResponse([
                $this->feederProduct('feeder-1', 'Verified Feeder Mug', 750),
            ]), 200);
        });

        $context = app(SalesContextService::class)->buildForBusiness($business);
        $this->assertCount(1, $context->feederProducts);
        $this->assertSame('Verified Feeder Mug', $context->feederProducts[0]['name']);
        $this->assertSame(750.0, $context->feederProducts[0]['variants'][0]['customer_unit_price']);

        $prompt = app(SalesContextService::class)->renderPromptContext($context);
        $this->assertStringContainsString('Verified Feeder Mug', $prompt);
        $this->assertStringContainsString('feeder_product_uuid: feeder-1', $prompt);
        $this->assertStringContainsString('750.00', $prompt);
        $this->assertStringContainsString('not orderable through Sellora yet', $prompt);
        $this->assertStringNotContainsString('Invented Product', $prompt);

        // Bust short-TTL catalog cache so the next discovery call hits Feeder again.
        app(FeederCatalogService::class)->forgetForBusiness($business);
        Cache::flush();
        $feederDown = true;

        $down = app(SalesContextService::class)->buildForBusiness($business);
        $this->assertSame([], $down->feederProducts);
        $this->assertContains(
            'Verified Feeder product information is unavailable right now.',
            $down->unavailable
        );
        $downPrompt = app(SalesContextService::class)->renderPromptContext($down);
        $this->assertStringContainsString('Verified Feeder product information is unavailable', $downPrompt);
        $this->assertStringNotContainsString('Verified Feeder Mug', $downPrompt);
    }

    public function test_client_rejects_invalid_product_uuid_without_http(): void
    {
        $this->expectException(\App\Domain\Integrations\Feeder\Client\FeederApiException::class);
        app(FeederIntegrationClient::class)->product(self::GRANT, '../etc/passwd');
    }

    private function connectBusiness(
        Business $business,
        string $companyUuid = 'ABC123XYZ0',
        string $grant = self::GRANT,
    ): FeederConnection {
        return FeederConnection::query()->create([
            'business_id' => $business->id,
            'grant_uuid' => 'ig_'.substr($companyUuid, 0, 10),
            'grant_token' => $grant,
            'feeder_company_uuid' => $companyUuid,
            'external_business_id' => 'test-local:'.$companyUuid,
            'environment_namespace' => 'test-local',
            'external_tenant_id' => FeederConnectionService::externalTenantIdFor($business),
            'status' => FeederConnectionStatus::Connected,
            'company_name' => 'Example Reseller',
            'scopes' => ['business:read', 'catalog:read', 'eligibility:read', 'grant:read', 'grant:revoke'],
            'authorized_at' => now(),
            'last_verified_at' => now(),
        ]);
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
     * @param  list<array<string, mixed>>  $products
     * @return array<string, mixed>
     */
    private function catalogPageResponse(array $products): array
    {
        return [
            'data' => [
                'products' => $products,
            ],
            'meta' => [
                'request_id' => 'req_test',
                'pagination' => [
                    'page' => 1,
                    'per_page' => 25,
                    'total' => count($products),
                    'last_page' => 1,
                ],
                'price_source' => 'ResellerProductPricing::defaultCustomerUnitPrice',
                'catalog_boundary' => 'reseller_portal_sellable',
                'stock_exposed' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function feederProduct(string $uuid, string $name, float $price): array
    {
        return [
            'product_uuid' => $uuid,
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)),
            'status' => 'ACTIVE',
            'sellable' => true,
            'price_locked' => true,
            'market_uuid' => 'mkt1',
            'currency_code' => 'LKR',
            'category' => ['id' => 'cat1', 'name' => 'General', 'slug' => 'general'],
            'descriptions' => [
                ['language_code' => 'en', 'description' => $name.' description'],
            ],
            'images' => [],
            'variants' => [[
                'variant_uuid' => $uuid.'-v1',
                'name' => 'Default',
                'barcode' => 'BC-'.$uuid,
                'is_active' => true,
                'weight' => 0.5,
                'sort_order' => 0,
                'customer_unit_price' => $price,
            ]],
            'updated_at' => now()->utc()->toIso8601String(),
            'published_at' => now()->utc()->toIso8601String(),
        ];
    }
}
