<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Businesses\Models\Business;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Services\CommerceWebhookProcessor;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Public commerce webhooks. Signature verification is mandatory.
 * CSRF is exempted for these paths only.
 */
class CommerceWebhookController extends Controller
{
    public function __construct(
        private readonly CommerceWebhookProcessor $webhooks,
    ) {}

    public function shopify(Request $request, string $token): Response
    {
        $connection = $this->webhooks->findByEndpointToken($token);
        if ($connection === null || $connection->provider !== CommerceProvider::Shopify) {
            return response('Not found', 404);
        }

        $raw = $request->getContent();
        $hmac = $request->header('X-Shopify-Hmac-Sha256');
        if (! $this->webhooks->verifyShopifyHmac($raw, $hmac, $connection)) {
            return response('Invalid signature', 401);
        }

        $topic = (string) $request->header('X-Shopify-Topic', 'unknown');
        $webhookId = (string) $request->header('X-Shopify-Webhook-Id', '');
        if ($webhookId === '') {
            $webhookId = hash('sha256', $raw);
        }

        if (! str_starts_with($topic, 'products/')) {
            return response('Ignored', 200);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response('Invalid JSON', 400);
        }

        $business = Business::query()->find($connection->business_id);
        if ($business === null) {
            return response('Not found', 404);
        }

        try {
            $this->webhooks->acceptShopify($business, $topic, $webhookId, $payload);
        } catch (InvalidArgumentException|Throwable) {
            // Acknowledge after signature validation to avoid infinite provider retries
            // only when processing is unsafe; still return 200 for duplicate/idempotent paths.
            return response('Accepted with processing error', 200);
        }

        return response('OK', 200);
    }

    public function woocommerce(Request $request, string $token): Response
    {
        $connection = $this->webhooks->findByEndpointToken($token);
        if ($connection === null || $connection->provider !== CommerceProvider::WooCommerce) {
            return response('Not found', 404);
        }

        $signature = $request->header('X-WC-Webhook-Signature')
            ?? $request->header('X-WC-Webhook-Secret');
        if (! $this->webhooks->verifyWooCommerceSignature($signature, $connection)) {
            // Also accept HMAC body signature when Woo sends base64 hmac.
            $raw = $request->getContent();
            $secret = (string) ($connection->webhook_secret ?? '');
            $calc = base64_encode(hash_hmac('sha256', $raw, $secret, true));
            if ($signature === null || ! hash_equals($calc, $signature)) {
                return response('Invalid signature', 401);
            }
        }

        $topic = (string) $request->header('X-WC-Webhook-Topic', 'unknown');
        $deliveryId = (string) $request->header('X-WC-Webhook-Delivery-ID', '');
        if ($deliveryId === '') {
            $deliveryId = hash('sha256', $request->getContent());
        }

        if (! str_contains($topic, 'product')) {
            return response('Ignored', 200);
        }

        $payload = $request->all();
        if ($payload === []) {
            $decoded = json_decode($request->getContent(), true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        $business = Business::query()->find($connection->business_id);
        if ($business === null) {
            return response('Not found', 404);
        }

        try {
            $this->webhooks->acceptWooCommerce($business, $topic, $deliveryId, $payload);
        } catch (Throwable) {
            return response('Accepted with processing error', 200);
        }

        return response('OK', 200);
    }
}
