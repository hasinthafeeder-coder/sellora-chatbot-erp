<?php

namespace App\Domain\Commerce\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Models\CommerceConnection;
use App\Domain\Commerce\Models\CommerceSyncEvent;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Verifies and accepts commerce webhooks with idempotent event processing.
 */
class CommerceWebhookProcessor
{
    public function __construct(
        private readonly CommerceProductSyncService $products,
    ) {}

    public function verifyShopifyHmac(string $rawBody, ?string $hmacHeader, CommerceConnection $connection): bool
    {
        $secret = (string) ($connection->webhook_secret ?? '');
        if ($secret === '' || $hmacHeader === null || $hmacHeader === '') {
            return false;
        }

        $digest = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));

        return hash_equals($digest, $hmacHeader);
    }

    public function verifyWooCommerceSignature(?string $signatureHeader, CommerceConnection $connection): bool
    {
        // WooCommerce webhook secret is compared as a plain shared secret header when configured.
        $secret = (string) ($connection->webhook_secret ?? '');
        if ($secret === '' || $signatureHeader === null || $signatureHeader === '') {
            return false;
        }

        return hash_equals($secret, $signatureHeader);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function acceptShopify(
        Business $business,
        string $topic,
        string $webhookId,
        array $payload,
    ): CommerceSyncEvent {
        $connection = $this->requireConnected($business, CommerceProvider::Shopify);

        return $this->products->acceptEvent(
            $business,
            CommerceProvider::Shopify,
            externalEventId: 'shopify:'.$webhookId,
            eventType: 'product.'.$topic,
            payload: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function acceptWooCommerce(
        Business $business,
        string $topic,
        string $deliveryId,
        array $payload,
    ): CommerceSyncEvent {
        $connection = $this->requireConnected($business, CommerceProvider::WooCommerce);

        return $this->products->acceptEvent(
            $business,
            CommerceProvider::WooCommerce,
            externalEventId: 'woocommerce:'.$deliveryId,
            eventType: 'product.'.$topic,
            payload: $payload,
        );
    }

    public function findByEndpointToken(string $token): ?CommerceConnection
    {
        if ($token === '') {
            return null;
        }

        return CommerceConnection::query()
            ->where('webhook_endpoint_token', $token)
            ->where('status', 'connected')
            ->first();
    }

    private function requireConnected(Business $business, CommerceProvider $provider): CommerceConnection
    {
        $connection = CommerceConnection::query()
            ->where('business_id', $business->id)
            ->where('provider', $provider->value)
            ->where('status', 'connected')
            ->first();

        if ($connection === null) {
            Log::info('commerce_webhook_rejected_disconnected', [
                'business_id' => $business->id,
                'provider' => $provider->value,
            ]);
            throw new InvalidArgumentException($provider->label().' is not connected.');
        }

        return $connection;
    }
}
