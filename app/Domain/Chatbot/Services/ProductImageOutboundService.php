<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Services\ProductImageService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Detects customer requests for product photos and queues tenant-scoped image replies.
 * Never sends another tenant's images. Respects connection outbound gates.
 */
class ProductImageOutboundService
{
    public function __construct(
        private readonly ProductImageService $images,
        private readonly WhatsAppOutboundDispatcher $outbound,
        private readonly HumanHandoverService $handover,
    ) {}

    public function maybeQueueProductImageReply(
        PlatformConnection $connection,
        Conversation $conversation,
        string $customerText,
        Message $assistantTextReply,
    ): ?Message {
        if (! $this->looksLikeImageRequest($customerText)) {
            return null;
        }

        if ($conversation->channel !== PlatformIdentifier::WhatsappBusiness->value) {
            return null;
        }

        if (! $connection->allowsOutboundDispatch()) {
            return null;
        }

        $businessId = (int) $conversation->business_id;
        $product = $this->resolveRequestedProduct($businessId, $customerText);

        if ($product === null) {
            $this->handover->requestHandover(
                $conversation->fresh(),
                HandoverReason::AiUncertain,
                note: 'Customer asked for a product photo but no matching catalog product was found.',
            );

            return null;
        }

        $resolved = $this->images->resolveDisplayImage($product);
        if ($resolved === null) {
            Log::info('product_image_outbound_missing', [
                'business_id' => $businessId,
                'conversation_id' => $conversation->id,
                'product_id' => $product->id,
            ]);

            $notice = $conversation->messages()->create([
                'role' => 'assistant',
                'visibility' => MessageVisibility::Customer,
                'content' => 'I found '.$product->name.' in our catalog, but a photo is not available yet. A teammate can send one if needed.',
                'auto_reply' => true,
                'delivery_status' => MessageDeliveryStatus::LocalOnly,
                'metadata' => [
                    'outcome' => 'success',
                    'product_image_missing' => true,
                    'product_id' => $product->id,
                    'in_reply_to_message_id' => data_get($assistantTextReply->metadata, 'in_reply_to_message_id'),
                ],
            ]);

            $this->outbound->queueIfApplicable($notice->fresh());

            return $notice;
        }

        $caption = $product->name;
        if ($product->variants->isNotEmpty()) {
            $first = $product->variants->first();
            if ($first !== null) {
                $caption .= ' — '.(string) $first->price;
            }
        }

        $imageMessage = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => $caption,
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::LocalOnly,
            'metadata' => [
                'outcome' => 'success',
                'outbound_media' => [
                    'kind' => 'image',
                    'disk' => ProductImageService::DISK,
                    'path' => $resolved['path'],
                    'mime' => $resolved['mime'],
                    'product_id' => $product->id,
                    'caption' => $caption,
                ],
                'in_reply_to_message_id' => data_get($assistantTextReply->metadata, 'in_reply_to_message_id'),
            ],
        ]);

        $this->outbound->queueIfApplicable($imageMessage->fresh());

        return $imageMessage;
    }

    public function looksLikeImageRequest(string $text): bool
    {
        $normalized = Str::lower(trim($text));
        if ($normalized === '') {
            return false;
        }

        $patterns = [
            '/\b(photo|photos|picture|pictures|image|images|pic|pics)\b/',
            '/\b(show|send|share|see)\b.{0,40}\b(photo|picture|image|pic)\b/',
            '/\b(what does it look like|look like)\b/',
            '/\bvisual catalog\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    private function resolveRequestedProduct(int $businessId, string $customerText): ?Product
    {
        $products = Product::query()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->with('variants')
            ->orderBy('name')
            ->limit(100)
            ->get();

        if ($products->isEmpty()) {
            return null;
        }

        $haystack = Str::lower($customerText);
        $best = null;
        $bestLen = 0;

        foreach ($products as $product) {
            $name = Str::lower((string) $product->name);
            $sku = Str::lower((string) $product->sku);

            if ($name !== '' && str_contains($haystack, $name) && mb_strlen($name) > $bestLen) {
                $best = $product;
                $bestLen = mb_strlen($name);
            }

            if ($sku !== '' && str_contains($haystack, $sku) && mb_strlen($sku) > $bestLen) {
                $best = $product;
                $bestLen = mb_strlen($sku);
            }
        }

        // Single-product catalog: allow generic "send a photo" to that product.
        if ($best === null && $products->count() === 1) {
            return $products->first();
        }

        return $best;
    }
}
