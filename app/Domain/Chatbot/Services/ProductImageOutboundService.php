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
 *
 * When the assistant reply fits WhatsApp limits, the photo or missing-photo notice
 * is attached to that same reply so Meta is charged for one delivered message.
 */
class ProductImageOutboundService
{
    public const IMAGE_CAPTION_MAX = 1024;

    public const TEXT_BODY_MAX = 4096;

    public function __construct(
        private readonly ProductImageService $images,
        private readonly WhatsAppOutboundDispatcher $outbound,
        private readonly HumanHandoverService $handover,
    ) {}

    /**
     * Attach a photo or missing-photo notice to the assistant reply when possible.
     * Returns an extra customer-visible message only when combining would drop text.
     */
    public function attachToAssistantReply(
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

        if ($this->alreadyPrepared($assistantTextReply)) {
            return $this->existingOverflowMessage($assistantTextReply);
        }

        $businessId = (int) $conversation->business_id;
        $product = $this->resolveRequestedProduct($businessId, $customerText);

        if ($product === null) {
            return null;
        }

        $resolved = $this->images->resolveDisplayImage($product);
        if ($resolved === null) {
            return $this->attachMissingPhotoNotice($conversation, $assistantTextReply, $product);
        }

        $assistantCaption = trim((string) $assistantTextReply->content);
        if ($assistantCaption !== '' && mb_strlen($assistantCaption) <= self::IMAGE_CAPTION_MAX) {
            $assistantTextReply->metadata = array_merge($assistantTextReply->metadata ?? [], [
                'outbound_media' => [
                    'kind' => 'image',
                    'disk' => ProductImageService::DISK,
                    'path' => $resolved['path'],
                    'mime' => $resolved['mime'],
                    'product_id' => $product->id,
                    'caption' => $assistantCaption,
                ],
                'combined_product_image' => true,
            ]);
            $assistantTextReply->save();

            return null;
        }

        return $this->createOverflowImageMessage(
            $conversation,
            $assistantTextReply,
            $product,
            $resolved,
        );
    }

    public function maybeQueueProductImageReply(
        PlatformConnection $connection,
        Conversation $conversation,
        string $customerText,
        Message $assistantTextReply,
    ): ?Message {
        $extra = $this->attachToAssistantReply(
            $connection,
            $conversation,
            $customerText,
            $assistantTextReply,
        );

        if ($extra !== null) {
            $this->outbound->queueIfApplicable($extra->fresh());
        }

        $this->handoverIfUnmatchedPhotoRequest($connection, $conversation, $customerText);

        return $extra;
    }

    public function handoverIfUnmatchedPhotoRequest(
        PlatformConnection $connection,
        Conversation $conversation,
        string $customerText,
    ): void {
        if (! $this->looksLikeImageRequest($customerText)) {
            return;
        }

        if ($conversation->channel !== PlatformIdentifier::WhatsappBusiness->value) {
            return;
        }

        if (! $connection->allowsOutboundDispatch()) {
            return;
        }

        if ($this->resolveRequestedProduct((int) $conversation->business_id, $customerText) !== null) {
            return;
        }

        $this->handover->requestHandover(
            $conversation->fresh(),
            HandoverReason::AiUncertain,
            note: 'Customer asked for a product photo but no matching catalog product was found.',
        );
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

    private function alreadyPrepared(Message $assistantTextReply): bool
    {
        if ((bool) data_get($assistantTextReply->metadata, 'combined_product_image') === true) {
            return true;
        }

        if ((bool) data_get($assistantTextReply->metadata, 'product_image_missing') === true) {
            return true;
        }

        return data_get($assistantTextReply->metadata, 'outbound_media.kind') === 'image';
    }

    private function existingOverflowMessage(Message $assistantTextReply): ?Message
    {
        $customerMessageId = data_get($assistantTextReply->metadata, 'in_reply_to_message_id');
        if ($customerMessageId === null) {
            return null;
        }

        return Message::query()
            ->where('conversation_id', $assistantTextReply->conversation_id)
            ->where('role', 'assistant')
            ->where('id', '!=', $assistantTextReply->id)
            ->where('metadata->in_reply_to_message_id', $customerMessageId)
            ->where(function ($query): void {
                $query->where('metadata->outbound_media->kind', 'image')
                    ->orWhere('metadata->product_image_missing', true);
            })
            ->orderBy('id')
            ->first();
    }

    private function attachMissingPhotoNotice(
        Conversation $conversation,
        Message $assistantTextReply,
        Product $product,
    ): ?Message {
        Log::info('product_image_outbound_missing', [
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'product_id' => $product->id,
        ]);

        $notice = 'I found '.$product->name.' in our catalog, but a photo is not available yet. A teammate can send one if needed.';
        $existing = trim((string) $assistantTextReply->content);
        $combined = $existing === '' ? $notice : $existing."\n\n".$notice;

        if (mb_strlen($combined) <= self::TEXT_BODY_MAX) {
            $assistantTextReply->content = $combined;
            $assistantTextReply->metadata = array_merge($assistantTextReply->metadata ?? [], [
                'product_image_missing' => true,
                'product_id' => $product->id,
            ]);
            $assistantTextReply->save();

            return null;
        }

        $overflow = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => $notice,
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::LocalOnly,
            'metadata' => [
                'outcome' => 'success',
                'product_image_missing' => true,
                'product_id' => $product->id,
                'in_reply_to_message_id' => data_get($assistantTextReply->metadata, 'in_reply_to_message_id'),
            ],
        ]);

        return $overflow;
    }

    /**
     * @param  array{path: string, mime: string}  $resolved
     */
    private function createOverflowImageMessage(
        Conversation $conversation,
        Message $assistantTextReply,
        Product $product,
        array $resolved,
    ): Message {
        $caption = $product->name;
        if ($product->variants->isNotEmpty()) {
            $first = $product->variants->first();
            if ($first !== null) {
                $caption .= ' — '.(string) $first->price;
            }
        }

        return $conversation->messages()->create([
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
