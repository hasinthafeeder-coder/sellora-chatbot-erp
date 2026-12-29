<?php

namespace App\Domain\Integrations\Feeder\Services;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Integrations\Feeder\Client\FeederApiException;
use App\Domain\Integrations\Feeder\Client\FeederIntegrationClient;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tenant-isolated Feeder catalog reads for Sellora.
 *
 * Cache policy (explicit):
 * - Short-lived page cache keyed by business_id + connection_id + query fingerprint.
 * - Cached payloads are never returned after revoke/disconnect (keys flushed).
 * - On Feeder timeout/auth failure, returns unavailable status — never fabricates products/prices.
 * - Cache is an optimization only; TTL expiry forces a fresh Feeder read.
 */
class FeederCatalogService
{
    public const CACHE_STATUS_FRESH = 'fresh';

    public const CACHE_STATUS_CACHED = 'cached';

    public const CACHE_STATUS_UNAVAILABLE = 'unavailable';

    public const CACHE_STATUS_DISCONNECTED = 'disconnected';

    public function __construct(
        private readonly FeederIntegrationClient $client,
        private readonly FeederConnectionService $connections,
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    /**
     * @param  array{
     *     page?: int,
     *     per_page?: int,
     *     search?: string,
     *     updated_since?: string
     * }  $query
     * @return array{
     *     status: string,
     *     products: list<array<string, mixed>>,
     *     pagination: array<string, int>|null,
     *     meta: array<string, mixed>,
     *     error: string|null,
     *     from_cache: bool
     * }
     */
    public function listForBusiness(Business $business, array $query = []): array
    {
        // Module off: no Feeder call and no cached catalog; the connection is kept.
        if (! $this->entitlements->isEnabled($business, BusinessModule::FeederIntegration)) {
            return $this->unavailable(
                self::CACHE_STATUS_DISCONNECTED,
                'Feeder integration is not enabled for this business.',
            );
        }

        $connection = $this->connections->findActiveForBusiness($business);
        if ($connection === null) {
            return $this->unavailable(
                self::CACHE_STATUS_DISCONNECTED,
                'No active Feeder connection for this business.',
            );
        }

        if (! $this->client->isConfigured()) {
            return $this->unavailable(
                self::CACHE_STATUS_UNAVAILABLE,
                'Feeder integration is not configured.',
            );
        }

        $normalizedQuery = $this->normalizeListQuery($query);
        $cacheKey = $this->pageCacheKey($business, $connection, $normalizedQuery);
        $ttl = $this->cacheTtlSeconds();

        if ($ttl > 0) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $this->isValidCachedPage($cached, $business, $connection)) {
                return array_merge($cached, [
                    'status' => self::CACHE_STATUS_CACHED,
                    'from_cache' => true,
                ]);
            }
        }

        try {
            $payload = $this->client->products($connection->grant_token, $normalizedQuery);
            $normalized = $this->normalizeListPayload($payload, $business, $connection);
        } catch (FeederApiException $e) {
            $this->markConnectionInvalidIfNeeded($connection, $e);

            return $this->unavailable(
                self::CACHE_STATUS_UNAVAILABLE,
                $this->safeErrorMessage($e),
            );
        } catch (Throwable) {
            return $this->unavailable(
                self::CACHE_STATUS_UNAVAILABLE,
                'Verified Feeder product information is temporarily unavailable.',
            );
        }

        if ($ttl > 0) {
            Cache::put($cacheKey, $normalized, $ttl);
            $this->rememberCacheKey($business, $connection, $cacheKey);
        }

        return array_merge($normalized, [
            'status' => self::CACHE_STATUS_FRESH,
            'from_cache' => false,
        ]);
    }

    /**
     * Flatten catalog pages for chatbot discovery (bounded).
     *
     * @return array{
     *     status: string,
     *     products: list<array<string, mixed>>,
     *     error: string|null,
     *     from_cache: bool
     * }
     */
    public function discoveryProductsForBusiness(Business $business, int $maxProducts = 50): array
    {
        $maxProducts = max(1, min(100, $maxProducts));
        $page = 1;
        $perPage = min(50, $maxProducts);
        $products = [];
        $fromCache = false;
        $lastStatus = self::CACHE_STATUS_DISCONNECTED;

        while (count($products) < $maxProducts) {
            $result = $this->listForBusiness($business, [
                'page' => $page,
                'per_page' => $perPage,
            ]);

            $lastStatus = $result['status'];
            $fromCache = $fromCache || $result['from_cache'];

            if (
                $result['status'] === self::CACHE_STATUS_UNAVAILABLE
                || $result['status'] === self::CACHE_STATUS_DISCONNECTED
            ) {
                return [
                    'status' => $result['status'],
                    'products' => [],
                    'error' => $result['error'],
                    'from_cache' => false,
                ];
            }

            foreach ($result['products'] as $product) {
                $products[] = $product;
                if (count($products) >= $maxProducts) {
                    break 2;
                }
            }

            $pagination = $result['pagination'] ?? null;
            $lastPage = is_array($pagination) ? (int) ($pagination['last_page'] ?? $page) : $page;
            if ($page >= $lastPage) {
                break;
            }
            $page++;
        }

        return [
            'status' => $fromCache ? self::CACHE_STATUS_CACHED : $lastStatus,
            'products' => $products,
            'error' => null,
            'from_cache' => $fromCache,
        ];
    }

    public function forgetForBusiness(Business $business, ?FeederConnection $connection = null): void
    {
        $connection ??= $this->connections->findLatestForBusiness($business);
        if ($connection === null) {
            return;
        }

        $indexKey = $this->cacheIndexKey($business, $connection);
        $keys = Cache::get($indexKey, []);
        if (is_array($keys)) {
            foreach ($keys as $key) {
                if (is_string($key) && $key !== '') {
                    Cache::forget($key);
                }
            }
        }
        Cache::forget($indexKey);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{page: int, per_page: int, search?: string, updated_since?: string}
     */
    private function normalizeListQuery(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = (int) ($query['per_page'] ?? 25);
        $perPage = max(1, min(50, $perPage));

        $normalized = [
            'page' => $page,
            'per_page' => $perPage,
        ];

        $search = trim((string) ($query['search'] ?? ''));
        if ($search !== '') {
            $normalized['search'] = mb_substr($search, 0, 100);
        }

        $updatedSince = trim((string) ($query['updated_since'] ?? ''));
        if ($updatedSince !== '') {
            $normalized['updated_since'] = $updatedSince;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     products: list<array<string, mixed>>,
     *     pagination: array<string, int>,
     *     meta: array<string, mixed>,
     *     error: null,
     *     business_id: int,
     *     connection_id: int,
     *     grant_uuid: string
     * }
     */
    private function normalizeListPayload(
        array $payload,
        Business $business,
        FeederConnection $connection,
    ): array {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $rawProducts = is_array($data['products'] ?? null) ? $data['products'] : null;

        if ($rawProducts === null) {
            throw new FeederApiException(
                'Feeder catalog response was malformed.',
                errorCode: 'INTERNAL_ERROR',
                httpStatus: 200,
                retryable: true,
            );
        }

        $products = [];
        foreach ($rawProducts as $row) {
            if (! is_array($row)) {
                continue;
            }
            $normalized = $this->normalizeProduct($row);
            if ($normalized !== null) {
                $products[] = $normalized;
            }
        }

        $pagination = is_array($meta['pagination'] ?? null) ? $meta['pagination'] : [];

        return [
            'products' => $products,
            'pagination' => [
                'page' => max(1, (int) ($pagination['page'] ?? 1)),
                'per_page' => max(1, (int) ($pagination['per_page'] ?? count($products))),
                'total' => max(0, (int) ($pagination['total'] ?? count($products))),
                'last_page' => max(1, (int) ($pagination['last_page'] ?? 1)),
            ],
            'meta' => [
                'price_source' => (string) ($meta['price_source'] ?? ''),
                'catalog_boundary' => (string) ($meta['catalog_boundary'] ?? ''),
                'stock_exposed' => (bool) ($meta['stock_exposed'] ?? false),
            ],
            'error' => null,
            'business_id' => (int) $business->id,
            'connection_id' => (int) $connection->id,
            'grant_uuid' => (string) $connection->grant_uuid,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalizeProduct(array $row): ?array
    {
        $uuid = trim((string) ($row['product_uuid'] ?? ''));
        $name = trim((string) ($row['name'] ?? ''));
        if ($uuid === '' || $name === '') {
            return null;
        }

        $variants = [];
        foreach (is_array($row['variants'] ?? null) ? $row['variants'] : [] as $variant) {
            if (! is_array($variant)) {
                continue;
            }
            $variantUuid = trim((string) ($variant['variant_uuid'] ?? ''));
            if ($variantUuid === '') {
                continue;
            }

            $price = $variant['customer_unit_price'] ?? null;
            if ($price !== null && ! is_numeric($price)) {
                continue;
            }

            $variants[] = [
                'variant_uuid' => $variantUuid,
                'name' => (string) ($variant['name'] ?? ''),
                'barcode' => isset($variant['barcode']) ? (string) $variant['barcode'] : null,
                'is_active' => (bool) ($variant['is_active'] ?? false),
                'customer_unit_price' => $price !== null ? round((float) $price, 2) : null,
                'suggested_price_min' => isset($variant['suggested_price_min']) && is_numeric($variant['suggested_price_min'])
                    ? round((float) $variant['suggested_price_min'], 2)
                    : null,
                'suggested_price_max' => isset($variant['suggested_price_max']) && is_numeric($variant['suggested_price_max'])
                    ? round((float) $variant['suggested_price_max'], 2)
                    : null,
            ];
        }

        $descriptions = [];
        foreach (is_array($row['descriptions'] ?? null) ? $row['descriptions'] : [] as $description) {
            if (! is_array($description)) {
                continue;
            }
            $descriptions[] = [
                'language_code' => (string) ($description['language_code'] ?? ''),
                'description' => (string) ($description['description'] ?? ''),
            ];
        }

        return [
            'product_uuid' => $uuid,
            'name' => $name,
            'slug' => (string) ($row['slug'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'sellable' => (bool) ($row['sellable'] ?? true),
            'price_locked' => (bool) ($row['price_locked'] ?? false),
            'market_uuid' => isset($row['market_uuid']) ? (string) $row['market_uuid'] : null,
            'currency_code' => isset($row['currency_code']) ? (string) $row['currency_code'] : null,
            'category' => is_array($row['category'] ?? null) ? [
                'id' => (string) ($row['category']['id'] ?? ''),
                'name' => (string) ($row['category']['name'] ?? ''),
                'slug' => (string) ($row['category']['slug'] ?? ''),
            ] : null,
            'descriptions' => $descriptions,
            'variants' => $variants,
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            'source' => 'feeder',
        ];
    }

    /**
     * @param  array<string, mixed>  $cached
     */
    private function isValidCachedPage(
        array $cached,
        Business $business,
        FeederConnection $connection,
    ): bool {
        return (int) ($cached['business_id'] ?? 0) === (int) $business->id
            && (int) ($cached['connection_id'] ?? 0) === (int) $connection->id
            && (string) ($cached['grant_uuid'] ?? '') === (string) $connection->grant_uuid
            && is_array($cached['products'] ?? null);
    }

    /**
     * @return array{
     *     status: string,
     *     products: list<array<string, mixed>>,
     *     pagination: null,
     *     meta: array<string, mixed>,
     *     error: string,
     *     from_cache: bool
     * }
     */
    private function unavailable(string $status, string $error): array
    {
        return [
            'status' => $status,
            'products' => [],
            'pagination' => null,
            'meta' => [],
            'error' => $error,
            'from_cache' => false,
        ];
    }

    /**
     * @param  array{page: int, per_page: int, search?: string, updated_since?: string}  $query
     */
    private function pageCacheKey(Business $business, FeederConnection $connection, array $query): string
    {
        return sprintf(
            'feeder:catalog:v1:%d:%d:%s',
            (int) $business->id,
            (int) $connection->id,
            hash('sha256', (string) json_encode($query))
        );
    }

    private function cacheIndexKey(Business $business, FeederConnection $connection): string
    {
        return sprintf(
            'feeder:catalog:index:%d:%d',
            (int) $business->id,
            (int) $connection->id,
        );
    }

    private function rememberCacheKey(Business $business, FeederConnection $connection, string $cacheKey): void
    {
        $indexKey = $this->cacheIndexKey($business, $connection);
        $keys = Cache::get($indexKey, []);
        if (! is_array($keys)) {
            $keys = [];
        }
        $keys[] = $cacheKey;
        Cache::put($indexKey, array_values(array_unique($keys)), max($this->cacheTtlSeconds(), 60) * 2);
    }

    private function cacheTtlSeconds(): int
    {
        return max(0, (int) config('feeder.catalog_cache_ttl_seconds', 60));
    }

    private function markConnectionInvalidIfNeeded(FeederConnection $connection, FeederApiException $e): void
    {
        if (! in_array($e->errorCode, ['GRANT_REVOKED', 'GRANT_EXPIRED', 'GRANT_INVALID'], true)) {
            return;
        }

        $connection->forceFill([
            'status' => $e->errorCode === 'GRANT_REVOKED'
                ? \App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus::Revoked
                : \App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus::Invalid,
            'revoked_at' => $e->errorCode === 'GRANT_REVOKED'
                ? ($connection->revoked_at ?? now())
                : $connection->revoked_at,
            'revocation_reason' => $connection->revocation_reason ?? $e->errorCode,
            'last_verified_at' => now(),
        ])->save();

        $this->forgetForBusiness($connection->business ?? Business::query()->find($connection->business_id), $connection);
    }

    private function safeErrorMessage(FeederApiException $e): string
    {
        return match ($e->errorCode) {
            'GRANT_REVOKED', 'GRANT_EXPIRED', 'GRANT_INVALID' => 'Feeder authorization is no longer valid.',
            'SERVICE_UNAUTHORIZED', 'SIGNATURE_INVALID' => 'Feeder integration authentication failed.',
            'NOT_READY' => 'Feeder integration API is not ready.',
            default => 'Verified Feeder product information is temporarily unavailable.',
        };
    }
}
