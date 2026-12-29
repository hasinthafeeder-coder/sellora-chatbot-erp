<?php

namespace App\Domain\Commerce\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Models\CommerceConnection;
use App\Domain\Commerce\Models\CommerceSyncEvent;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Incremental product sync for connected Shopify / WooCommerce stores.
 *
 * Source-of-truth for Sellora catalog writes remains Product / ProductVariant.
 * Remote failures are recorded honestly; sync events are idempotent by provider event id.
 */
class CommerceProductSyncService
{
    public function __construct(
        private readonly CommerceConnectionService $connections,
    ) {}

    /**
     * Accept a verified webhook/event and upsert catalog rows when possible.
     *
     * @param  array<string, mixed>  $payload
     */
    public function acceptEvent(
        Business $business,
        CommerceProvider $provider,
        string $externalEventId,
        string $eventType,
        array $payload,
    ): CommerceSyncEvent {
        $connection = $this->connections->find($business, $provider);
        if ($connection === null || $connection->status !== 'connected') {
            throw new InvalidArgumentException($provider->label().' is not connected for this business.');
        }

        $existing = CommerceSyncEvent::query()
            ->where('commerce_connection_id', $connection->id)
            ->where('external_event_id', $externalEventId)
            ->first();

        if ($existing !== null) {
            // Provider redelivery of a failed event is the recovery path; terminal events are replay no-ops.
            return $existing->status === 'failed'
                ? $this->processEvent($existing)
                : $existing;
        }

        try {
            $event = CommerceSyncEvent::query()->create([
                'business_id' => $business->id,
                'commerce_connection_id' => $connection->id,
                'external_event_id' => $externalEventId,
                'event_type' => $eventType,
                'status' => 'accepted',
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return CommerceSyncEvent::query()
                ->where('commerce_connection_id', $connection->id)
                ->where('external_event_id', $externalEventId)
                ->firstOrFail();
        }

        return $this->processEvent($event);
    }

    public function processEvent(CommerceSyncEvent $event): CommerceSyncEvent
    {
        return DB::transaction(function () use ($event): CommerceSyncEvent {
            /** @var CommerceSyncEvent $locked */
            $locked = CommerceSyncEvent::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, ['processed', 'ignored'], true)) {
                return $locked;
            }

            $connection = CommerceConnection::query()->find($locked->commerce_connection_id);
            if ($connection === null || $connection->status !== 'connected') {
                $locked->status = 'failed';
                $locked->last_error = 'Commerce connection unavailable.';
                $locked->save();

                return $locked->refresh();
            }

            try {
                $provider = $connection->provider instanceof CommerceProvider
                    ? $connection->provider
                    : CommerceProvider::from((string) $connection->provider);

                $payload = is_array($locked->payload) ? $locked->payload : [];

                if (str_contains($locked->event_type, 'product')) {
                    // Savepoint: a failure mid-upsert must not leave a partial product/variant behind.
                    DB::transaction(fn () => $this->upsertProductFromPayload($connection, $provider, $payload));
                } else {
                    $locked->status = 'ignored';
                    $locked->processed_at = now();
                    $locked->last_error = 'Event type is not handled by product sync.';
                    $locked->save();

                    return $locked->refresh();
                }

                $locked->status = 'processed';
                $locked->processed_at = now();
                $locked->last_error = null;
                $locked->save();

                $connection->last_sync_at = now();
                $connection->last_error = null;
                $connection->save();

                return $locked->refresh();
            } catch (Throwable $exception) {
                $error = mb_substr($exception->getMessage(), 0, 500);

                Log::warning('commerce_sync_event_failed', [
                    'event_id' => $locked->id,
                    'business_id' => $locked->business_id,
                    'error_class' => class_basename($exception),
                    'error' => $error,
                ]);

                $locked->status = 'failed';
                $locked->last_error = $error;
                $locked->save();

                // One bad event is not a connection failure; keep the connection accepting other events.
                $connection->last_error = $error;
                $connection->save();

                return $locked->refresh();
            }
        });
    }

    /**
     * Pull a single remote product page for initial import (operator-triggered).
     *
     * @return array{imported: int, skipped: int, error: ?string}
     */
    public function pullProducts(Business $business, CommerceProvider $provider, int $limit = 25): array
    {
        $connection = $this->connections->find($business, $provider);
        if ($connection === null || $connection->status !== 'connected') {
            throw new InvalidArgumentException($provider->label().' is not connected.');
        }

        $credentials = $connection->credentials();
        $domain = (string) $connection->shop_domain;

        try {
            $products = match ($provider) {
                CommerceProvider::Shopify => $this->fetchShopifyProducts($domain, $credentials, $limit),
                CommerceProvider::WooCommerce => $this->fetchWooProducts($domain, $credentials, $limit),
            };
        } catch (Throwable $exception) {
            $connection->last_error = $exception->getMessage();
            $connection->status = 'error';
            $connection->save();

            return ['imported' => 0, 'skipped' => 0, 'error' => $exception->getMessage()];
        }

        $imported = 0;
        $skipped = 0;
        foreach ($products as $productPayload) {
            $externalId = (string) ($productPayload['id'] ?? '');
            if ($externalId === '') {
                $skipped++;
                continue;
            }

            $event = $this->acceptEvent(
                $business,
                $provider,
                externalEventId: 'pull:'.$provider->value.':product:'.$externalId.':'.md5(json_encode($productPayload) ?: $externalId),
                eventType: 'product.pull',
                payload: $productPayload,
            );

            if ($event->status === 'processed') {
                $imported++;
            } else {
                $skipped++;
            }
        }

        return ['imported' => $imported, 'skipped' => $skipped, 'error' => null];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function upsertProductFromPayload(
        CommerceConnection $connection,
        CommerceProvider $provider,
        array $payload,
    ): void {
        $businessId = (int) $connection->business_id;
        $externalId = (string) ($payload['id'] ?? '');
        if ($externalId === '') {
            throw new InvalidArgumentException('Remote product id is required.');
        }

        $name = trim((string) ($payload['title'] ?? $payload['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Remote product name is required.');
        }

        $sku = $this->resolveSku($provider, $payload, $externalId);
        $price = $this->resolvePrice($payload);
        $available = $this->resolveAvailability($payload);

        $product = Product::query()
            ->where('business_id', $businessId)
            ->where('external_commerce_key', $provider->value.':'.$externalId)
            ->first();

        if ($product === null) {
            // Fallback: match by SKU within tenant to avoid silent duplicates.
            $variant = ProductVariant::query()
                ->where('sku', $sku)
                ->whereHas('product', fn ($q) => $q->where('business_id', $businessId))
                ->with('product')
                ->first();

            $product = $variant?->product;
        }

        if ($product === null) {
            $product = Product::query()->create([
                'business_id' => $businessId,
                'sku' => $sku,
                'name' => $name,
                'description' => mb_substr(strip_tags((string) ($payload['body_html'] ?? $payload['description'] ?? '')), 0, 5000),
                'is_active' => true,
                'external_commerce_key' => $provider->value.':'.$externalId,
            ]);

            ProductVariant::query()->create([
                'product_id' => $product->id,
                'sku' => $sku.'-VAR',
                'name' => 'Default',
                'price' => $price,
                'cost_price' => null,
                'is_available' => $available,
                'attributes' => [
                    'commerce_provider' => $provider->value,
                    'commerce_product_id' => $externalId,
                ],
            ]);

            return;
        }

        $product->name = $name;
        $product->external_commerce_key = $provider->value.':'.$externalId;
        $product->save();

        $variant = $product->variants()->orderBy('id')->first();
        if ($variant === null) {
            ProductVariant::query()->create([
                'product_id' => $product->id,
                'sku' => $sku.'-VAR',
                'name' => 'Default',
                'price' => $price,
                'is_available' => $available,
                'attributes' => [
                    'commerce_provider' => $provider->value,
                    'commerce_product_id' => $externalId,
                ],
            ]);

            return;
        }

        // Price/availability update only — stock remains inventory-domain owned.
        $variant->price = $price;
        $variant->is_available = $available;
        $variant->save();
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return list<array<string, mixed>>
     */
    private function fetchShopifyProducts(string $domain, array $credentials, int $limit): array
    {
        $token = (string) ($credentials['access_token'] ?? '');
        $response = Http::timeout(20)
            ->withHeaders([
                'X-Shopify-Access-Token' => $token,
                'Accept' => 'application/json',
            ])
            ->get('https://'.$domain.'/admin/api/2024-10/products.json', [
                'limit' => max(1, min(50, $limit)),
            ]);

        if (! $response->successful()) {
            throw new InvalidArgumentException('Shopify product pull failed (HTTP '.$response->status().').');
        }

        $products = $response->json('products');

        return is_array($products) ? $products : [];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return list<array<string, mixed>>
     */
    private function fetchWooProducts(string $domain, array $credentials, int $limit): array
    {
        $response = Http::timeout(20)
            ->withBasicAuth(
                (string) ($credentials['consumer_key'] ?? ''),
                (string) ($credentials['consumer_secret'] ?? ''),
            )
            ->get('https://'.$domain.'/wp-json/wc/v3/products', [
                'per_page' => max(1, min(50, $limit)),
            ]);

        if (! $response->successful()) {
            throw new InvalidArgumentException('WooCommerce product pull failed (HTTP '.$response->status().').');
        }

        $products = $response->json();

        return is_array($products) ? $products : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSku(CommerceProvider $provider, array $payload, string $externalId): string
    {
        $variants = $payload['variants'] ?? null;
        if (is_array($variants) && isset($variants[0]) && is_array($variants[0])) {
            $sku = trim((string) ($variants[0]['sku'] ?? ''));
            if ($sku !== '') {
                return $sku;
            }
        }

        $sku = trim((string) ($payload['sku'] ?? ''));
        if ($sku !== '') {
            return $sku;
        }

        return strtoupper($provider->value).'-'.$externalId;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolvePrice(array $payload): string
    {
        $variants = $payload['variants'] ?? null;
        if (is_array($variants) && isset($variants[0]) && is_array($variants[0])) {
            $price = $variants[0]['price'] ?? null;
            if ($price !== null && $price !== '') {
                return Money::of($price, 'Commerce product price');
            }
        }

        $price = $payload['price'] ?? $payload['regular_price'] ?? '0.00';

        return Money::of($price === '' ? '0.00' : $price, 'Commerce product price');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveAvailability(array $payload): bool
    {
        if (array_key_exists('status', $payload)) {
            $status = strtolower((string) $payload['status']);
            if (in_array($status, ['draft', 'archived', 'private'], true)) {
                return false;
            }
        }

        $variants = $payload['variants'] ?? null;
        if (is_array($variants) && isset($variants[0]) && is_array($variants[0])) {
            if (array_key_exists('available', $variants[0])) {
                return (bool) $variants[0]['available'];
            }
        }

        return true;
    }
}
