<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\AI\Support\AiReplyKey;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use Illuminate\Http\Client\Request;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Message;
use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Domain\Media\Services\InboundMediaStorageService;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Services\ProductImageService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * Inbound image/audio + outbound product image messaging (mocked providers).
 */
class InboundMediaMessagingTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const TEST_ROLE = 'owner';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.graph_version' => 'v21.0',
            'meta.http_timeout' => 10,
            'meta.whatsapp.customer_service_window_hours' => 24,
            'meta.whatsapp.fallback_template_name' => null,
            'ai.vision_enabled' => true,
            'ai.transcription_driver' => 'mock',
            'ai.gateway.sleep_enabled' => false,
        ]);

        Storage::fake('inbound_chat_media');
        Storage::fake('product_images');
    }

    public function test_inbound_image_with_vision_feeds_conversation_manager_pipeline(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $visionCalls = 0;
        $salesCalls = 0;
        $this->mockVisionAndSalesAi(
            interpretation: 'Looks similar to Demo Mug; stock cannot be confirmed from the photo.',
            salesReply: 'This looks similar to our Demo Mug in the catalog. I cannot confirm stock from the photo alone.',
            visionCalls: $visionCalls,
            salesCalls: $salesCalls,
        );

        Http::fake([
            'graph.facebook.com/*/media-img-1' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-1.bin',
                'mime_type' => 'image/jpeg',
                'sha256' => 'abc',
                'file_size' => 12,
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200, [
                'Content-Type' => 'image/jpeg',
            ]),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.IMG1']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.IMG1', 'media-img-1', 'What is this product?'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertSame('What is this product?', data_get($customer->metadata, 'original_caption'));
        $this->assertMatchesRegularExpression(
            '/^Customer sent a photo\.\nCaption: What is this product\?\nPhoto interpretation: .+/s',
            (string) $customer->content,
        );
        $this->assertStringContainsString('Demo Mug', (string) data_get($customer->metadata, 'image_interpretation'));
        $this->assertTrue((bool) data_get($customer->metadata, 'vision_processed'));
        $this->assertTrue((bool) data_get($customer->metadata, 'from_image_vision'));

        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertStringContainsString('Demo Mug', $assistant->content);
        $this->assertFalse((bool) data_get($assistant->metadata, 'media_reply'));
        $this->assertSame(MessageDeliveryStatus::Accepted, $assistant->delivery_status);
        $this->assertSame(1, $visionCalls);
        $this->assertGreaterThanOrEqual(1, $salesCalls);
    }

    public function test_all_ai_calls_behind_an_image_reply_share_one_reply_key_with_cost(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');
        $this->fakeGeminiAndWhatsApp('media-img-cost', 'image/jpeg', $this->tinyJpegBytes());

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.COST.IMG', 'media-img-cost', 'Meka thiyenawada?'),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertReplyCalls($business, 'wamid.IN.COST.IMG', ['vision', 'sales_reply', 'order_extraction']);
    }

    public function test_all_ai_calls_behind_a_voice_reply_share_one_reply_key_with_cost(): void
    {
        config(['ai.transcription_driver' => 'gemini']);
        $this->app->forgetInstance(AudioTranscriptionInterface::class);

        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');
        $this->fakeGeminiAndWhatsApp('media-aud-cost', 'audio/ogg', 'OggS-fake-audio-bytes');

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.COST.AUD', 'media-aud-cost'),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertReplyCalls($business, 'wamid.IN.COST.AUD', ['transcription', 'sales_reply', 'order_extraction']);
        $this->assertSame('Gemini says hello', Message::query()->where('role', 'customer')->sole()->content);
    }

    /**
     * @param  list<string>  $purposes
     */
    private function assertReplyCalls(Business $business, string $providerMessageId, array $purposes): void
    {
        $events = AiRequestEvent::query()->orderBy('id')->get();

        $this->assertSame($purposes, $events->pluck('purpose')->all());
        $this->assertSame([AiReplyKey::for($providerMessageId)], $events->pluck('reply_key')->unique()->values()->all());
        $this->assertSame([$business->id], $events->pluck('business_id')->unique()->values()->all());

        foreach ($events as $event) {
            $this->assertSame([100, 40, 10, 5], [
                $event->input_tokens, $event->cached_input_tokens, $event->output_tokens, $event->thinking_tokens,
            ]);
            // (60 x 0.30 + 40 x 0.03 + 15 x 2.50) / 1,000,000
            $this->assertSame('0.0000567000', $event->cost_usd);
            $this->assertSame(config('ai_pricing.version'), $event->price_version);
        }
    }

    private function fakeGeminiAndWhatsApp(string $mediaId, string $mime, string $bytes): void
    {
        config(['ai.gemini.api_key' => 'test-gemini-key', 'ai.gemini.model' => 'gemini-3.5-flash-lite']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => fn (Request $request) => Http::response([
                'status' => 'completed',
                'model' => 'gemini-3.5-flash-lite',
                'usage' => [
                    'total_input_tokens' => 100,
                    'total_cached_tokens' => 40,
                    'total_output_tokens' => 10,
                    'total_thought_tokens' => 5,
                    'total_tokens' => 115,
                ],
                'steps' => [['type' => 'model_output', 'content' => [[
                    'type' => 'text',
                    'text' => AiProviderTestResponses::isOrderExtractionPrompt((string) $request->data()['system_instruction'])
                        ? AiProviderTestResponses::notReadyExtraction()->text
                        : 'Gemini says hello',
                ]]]],
            ]),
            "graph.facebook.com/*/{$mediaId}" => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/file.bin',
                'mime_type' => $mime,
            ]),
            'scontent.xx.fbcdn.net/*' => Http::response($bytes),
            'graph.facebook.com/*/phone-media/messages' => Http::response(['messages' => [['id' => 'wamid.OUT.COST']]]),
        ]);
    }

    public function test_inbound_image_does_not_queue_product_image_or_photo_request_handover(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'MUG-VISION',
            'name' => 'Demo Mug',
            'description' => 'Ceramic mug',
            'is_active' => true,
        ]);

        $path = $business->id.'/products/'.$product->id.'/demo.jpg';
        Storage::disk(ProductImageService::DISK)->put($path, $this->tinyJpegBytes());
        $product->forceFill([
            'image_path' => $path,
            'image_mime' => 'image/jpeg',
        ])->save();

        // Second active product so a null name-match cannot fall through to single-product shortcut alone;
        // interpretation still names Demo Mug (would false-trigger outbound without the guard).
        Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'OTHER-1',
            'name' => 'Other Item',
            'description' => 'Other',
            'is_active' => true,
        ]);

        $visionCalls = 0;
        $salesCalls = 0;
        $this->mockVisionAndSalesAi(
            interpretation: 'Looks similar to Demo Mug in the catalog.',
            salesReply: 'That looks like our Demo Mug. I cannot confirm stock from the photo alone.',
            visionCalls: $visionCalls,
            salesCalls: $salesCalls,
        );

        Http::fake([
            'graph.facebook.com/*/media-img-guard' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-guard.bin',
                'mime_type' => 'image/jpeg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.IMG.GUARD']],
            ], 200),
            'graph.facebook.com/*/phone-media/media' => Http::response(['id' => 'should-not-upload'], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.IMG.GUARD', 'media-img-guard', 'Is this Demo Mug?'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertSame('Is this Demo Mug?', data_get($customer->metadata, 'original_caption'));
        $this->assertStringContainsString("Caption: Is this Demo Mug?\n", (string) $customer->content);
        $this->assertTrue((bool) data_get($customer->metadata, 'from_image_vision'));

        $this->assertSame(0, Message::query()->where('metadata->outbound_media->kind', 'image')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(
            ConversationStatus::AiHandling,
            Message::query()->where('role', 'assistant')->first()?->conversation?->fresh()->status,
        );
        Http::assertNotSent(fn ($request) => str_ends_with(rtrim($request->url(), '/'), '/media')
            && str_contains($request->url(), 'phone-media'));
    }

    public function test_inbound_image_vision_does_not_bypass_order_proposal_safeguards(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $visionCalls = 0;
        $salesCalls = 0;
        $this->mockVisionAndSalesAi(
            interpretation: 'Customer wants to confirm order for Demo Mug now.',
            salesReply: 'Please confirm the itemized summary with your name, phone, and address before I can propose an order.',
            visionCalls: $visionCalls,
            salesCalls: $salesCalls,
        );

        Http::fake([
            'graph.facebook.com/*/media-img-order' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-order.bin',
                'mime_type' => 'image/jpeg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.IMG.ORDER']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.IMG.ORDER', 'media-img-order', 'Confirm my order'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertFalse((bool) data_get($assistant->metadata, 'order_proposal.persisted'));
        $this->assertSame(0, Order::query()->count());
        $this->assertFalse((bool) data_get($assistant->metadata, 'media_reply'));
    }

    public function test_inbound_image_when_vision_disabled_explains_and_handsover(): void
    {
        config(['ai.vision_enabled' => false]);

        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/media-img-2' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-2.bin',
                'mime_type' => 'image/jpeg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.IMG2']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.IMG2', 'media-img-2'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertStringContainsString('cannot analyse images', strtolower($assistant->content));

        $conversation = $assistant->conversation;
        $this->assertNotNull($conversation);
        $this->assertSame(ConversationStatus::NeedsHuman, $conversation->fresh()->status);

        $this->assertHandoverNoticeAccepted($assistant, 'wamid.OUT.IMG2');
    }

    public function test_inbound_image_vision_failure_handover_notice_is_sent(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')->andReturn(new AiProviderResponse(text: '   ', provider: 'gemini'));
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/media-img-vfail' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-vfail.bin',
                'mime_type' => 'image/jpeg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.VFAIL']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.VFAIL', 'media-img-vfail'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $assistant = Message::query()->where('role', 'assistant')->sole();
        $this->assertStringContainsString('could not analyse', strtolower($assistant->content));
        $this->assertSame(ConversationStatus::NeedsHuman, $assistant->conversation->fresh()->status);
        $this->assertHandoverNoticeAccepted($assistant, 'wamid.OUT.VFAIL');
    }

    public function test_media_handover_notice_reaches_sent_after_provider_status(): void
    {
        config(['ai.vision_enabled' => false]);

        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/media-img-sent' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-sent.bin',
                'mime_type' => 'image/jpeg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.SENT']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.SENT', 'media-img-sent'),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        app(WhatsAppOutboundDispatcher::class)->applyProviderStatus($connection, 'wamid.OUT.SENT', 'sent');

        $assistant = Message::query()->where('role', 'assistant')->sole();
        $this->assertSame(MessageDeliveryStatus::Sent, $assistant->delivery_status);
    }

    public function test_media_from_conversation_already_under_human_control_sends_no_automatic_reply(): void
    {
        config(['ai.vision_enabled' => false]);

        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
            'last_customer_inbound_at' => now(),
        ])->save();

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/media-img-human' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-img-human.bin',
                'mime_type' => 'image/jpeg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response($this->tinyJpegBytes(), 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.HUMAN']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.HUMAN', 'media-img-human'),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/phone-media/messages'));
        $this->assertSame(0, Message::query()
            ->where('role', 'assistant')
            ->whereNotNull('provider_message_id')
            ->count());
        $this->assertSame(ConversationStatus::NeedsHuman, $conversation->fresh()->status);
    }

    public function test_queued_handover_notice_is_cancelled_when_staff_assign_or_resolve_before_dispatch(): void
    {
        [$user, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'status' => ConversationStatus::Assigned,
            'needs_human' => true,
            'assigned_to_user_id' => $user->id,
            'last_customer_inbound_at' => now(),
        ])->save();

        $notice = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'A teammate will follow up shortly.',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
            'metadata' => ['media_reply' => true, 'handover_notice' => true],
        ]);

        Http::fake();

        $result = app(WhatsAppOutboundDispatcher::class)->dispatchNow($notice->id);

        Http::assertNothingSent();
        $this->assertSame(MessageDeliveryStatus::Cancelled, $result->delivery_status);
    }

    public function test_handover_notice_flag_does_not_let_ordinary_auto_replies_bypass_human_control(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
            'last_customer_inbound_at' => now(),
        ])->save();

        $ordinary = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'AI reply generated before handover.',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
            'metadata' => [],
        ]);

        Http::fake();

        $result = app(WhatsAppOutboundDispatcher::class)->dispatchNow($ordinary->id);

        Http::assertNothingSent();
        $this->assertSame(MessageDeliveryStatus::Cancelled, $result->delivery_status);
    }

    public function test_inbound_image_download_failure_is_graceful_and_idempotent_on_retry(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        Http::fake([
            'graph.facebook.com/*/missing-media' => Http::response(['error' => ['message' => 'not found']], 404),
        ]);

        $payload = $this->inboundImagePayload('wamid.IN.IMG3', 'missing-media');
        $event = $this->makeWebhookEvent($business->id, $connection->id, $payload);
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('provider_message_id', 'wamid.IN.IMG3')->count());
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());

        $event2 = $this->makeWebhookEvent($business->id, $connection->id, $payload);
        app()->call([new ProcessPlatformWebhookEvent($event2->id), 'handle']);
        $this->assertSame(1, Message::query()->where('provider_message_id', 'wamid.IN.IMG3')->count());
    }

    public function test_inbound_audio_transcription_feeds_text_pipeline(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $this->mockVisionAi('Yes, we can help with availability — please share the product name.');

        Http::fake([
            'graph.facebook.com/*/media-aud-1' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-aud-1.bin',
                'mime_type' => 'audio/ogg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response('OggS-fake-audio-bytes', 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.AUD1']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.AUD1', 'media-aud-1'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertStringContainsString('product available', strtolower($customer->content));
        $this->assertTrue((bool) data_get($customer->metadata, 'from_audio_transcription'));

        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
    }

    public function test_inbound_audio_when_transcription_unavailable_handsover(): void
    {
        config(['ai.transcription_driver' => 'unavailable']);
        $this->app->forgetInstance(AudioTranscriptionInterface::class);

        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        Http::fake([
            'graph.facebook.com/*/media-aud-2' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-aud-2.bin',
                'mime_type' => 'audio/ogg',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response('OggS-fake-audio-bytes', 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.AUD2']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.AUD2', 'media-aud-2'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertStringContainsString('transcription', strtolower($assistant->content));
        $this->assertSame(ConversationStatus::NeedsHuman, $assistant->conversation->fresh()->status);

        $this->assertHandoverNoticeAccepted($assistant, 'wamid.OUT.AUD2');
    }

    public function test_unsupported_audio_mime_does_not_store_or_call_ai(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/media-aud-bad' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-aud-bad.bin',
                'mime_type' => 'audio/flac',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response('flac-bytes', 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.AUD.BAD', 'media-aud-bad'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $failed = Message::query()->where('provider_message_id', 'wamid.IN.AUD.BAD')->first();
        $this->assertNotNull($failed);
        $this->assertTrue((bool) data_get($failed->metadata, 'inbound_media_failed'));
    }

    public function test_parameterized_audio_mime_is_normalized_and_accepted(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $this->mockVisionAi('Yes, we can help with availability — please share the product name.');

        Http::fake([
            'graph.facebook.com/*/media-aud-opus' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-aud-opus.bin',
                'mime_type' => 'audio/ogg; codecs=opus',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response('OggS-fake-opus-bytes', 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.AUD.OPUS']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.AUD.OPUS', 'media-aud-opus'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertTrue((bool) data_get($customer->metadata, 'from_audio_transcription'));
        $this->assertSame('audio/ogg', data_get($customer->metadata, 'inbound_media.mime_type'));
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
    }

    public function test_parameterized_unsupported_audio_mime_is_still_rejected(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/media-aud-flac-param' => Http::response([
                'url' => 'https://scontent.xx.fbcdn.net/v/media-aud-flac-param.bin',
                'mime_type' => 'audio/flac; rate=44100',
            ], 200),
            'scontent.xx.fbcdn.net/*' => Http::response('flac-bytes', 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.AUD.FLAC.PARAM', 'media-aud-flac-param'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $failed = Message::query()->where('provider_message_id', 'wamid.IN.AUD.FLAC.PARAM')->first();
        $this->assertNotNull($failed);
        $this->assertTrue((bool) data_get($failed->metadata, 'inbound_media_failed'));
    }

    public function test_inbound_image_ai_recovery_reuses_persisted_vision_without_redownload(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        $persistedContent = "Customer sent a photo.\nCaption: What is this?\nPhoto interpretation: Looks like Demo Mug.";

        $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => $persistedContent,
            'provider_message_id' => 'wamid.IN.IMG.RECOVER',
            'delivery_status' => MessageDeliveryStatus::LocalOnly,
            'metadata' => [
                'source' => 'whatsapp_webhook',
                'from_image_vision' => true,
                'vision_processed' => true,
                'original_caption' => 'What is this?',
                'image_interpretation' => 'Looks like Demo Mug.',
                'inbound_media' => [
                    'kind' => 'image',
                    'mime_type' => 'image/jpeg',
                    'provider_media_id' => 'media-img-recover',
                ],
                'ai_error' => true,
                'ai_outcome' => 'timeout',
                'ai_retryable' => true,
            ],
        ]);

        $salesCalls = 0;
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt, string $userMessage = '', array $options = []) use (&$salesCalls) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                if (str_contains($systemPrompt, 'vision interpreter')
                    || (isset($options['attachments']) && is_array($options['attachments']) && $options['attachments'] !== [])) {
                    $this->fail('Image recovery incorrectly re-invoked vision analysis.');
                }

                $salesCalls++;

                return new AiProviderResponse(text: 'Recovered image reply about Demo Mug.', provider: 'gemini');
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.IMG.RECOVER']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundImagePayload('wamid.IN.IMG.RECOVER', 'media-img-recover', 'What is this?'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertSame($persistedContent, $customer->content);
        $this->assertSame('What is this?', data_get($customer->metadata, 'original_caption'));
        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame('Recovered image reply about Demo Mug.', Message::query()->where('role', 'assistant')->value('content'));
        $this->assertSame(0, Message::query()->where('metadata->outbound_media->kind', 'image')->count());
        $this->assertSame(1, $salesCalls);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'media-img-recover'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'fbcdn.net'));
    }

    public function test_inbound_image_checkpoints_vision_before_conversation_manager_failure(): void
    {
        config([
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
        ]);

        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $visionCalls = 0;
        $salesAttempts = 0;
        $mediaMetaFetches = 0;

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt, string $userMessage = '', array $options = []) use (
                &$visionCalls,
                &$salesAttempts,
            ) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                $hasAttachments = isset($options['attachments'])
                    && is_array($options['attachments'])
                    && $options['attachments'] !== [];

                if ($hasAttachments || str_contains($systemPrompt, 'vision interpreter')) {
                    $visionCalls++;

                    return new AiProviderResponse(
                        text: 'Looks similar to Demo Mug; stock unknown from photo.',
                        provider: 'gemini',
                    );
                }

                $salesAttempts++;
                if ($salesAttempts === 1) {
                    throw new AiGatewayException(
                        message: 'Gemini API network/timeout error: timed out',
                        outcome: AiRequestOutcome::Timeout,
                        retryable: true,
                        provider: 'gemini',
                    );
                }

                return new AiProviderResponse(text: 'Recovered after vision checkpoint.', provider: 'gemini');
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake(function (Request $request) use (&$mediaMetaFetches) {
            $url = $request->url();
            // Count only Graph media metadata GETs (not the CDN binary URL).
            if (str_contains($url, 'graph.facebook.com') && str_contains($url, '/media-img-checkpoint')) {
                $mediaMetaFetches++;

                return Http::response([
                    'url' => 'https://scontent.xx.fbcdn.net/v/checkpoint-bytes.bin',
                    'mime_type' => 'image/jpeg',
                ], 200);
            }
            if (str_contains($url, 'fbcdn.net')) {
                return Http::response($this->tinyJpegBytes(), 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_contains($url, '/messages')) {
                return Http::response(['messages' => [['id' => 'wamid.OUT.IMG.CHECKPOINT']]], 200);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $payload = $this->inboundImagePayload(
            'wamid.IN.IMG.CHECKPOINT',
            'media-img-checkpoint',
            'Identify this please',
        );
        $event = $this->makeWebhookEvent($business->id, $connection->id, $payload);

        try {
            app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);
            $this->fail('Expected WhatsAppInboundAiRetryableException after sales timeout');
        } catch (WhatsAppInboundAiRetryableException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
        }

        $customer = Message::query()->where('provider_message_id', 'wamid.IN.IMG.CHECKPOINT')->first();
        $this->assertNotNull($customer);
        $this->assertTrue((bool) data_get($customer->metadata, 'from_image_vision'));
        $this->assertSame('Identify this please', data_get($customer->metadata, 'original_caption'));
        $this->assertStringContainsString('Caption: Identify this please', (string) $customer->content);
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(1, $visionCalls);
        $this->assertSame(1, $salesAttempts);
        $this->assertSame(1, $mediaMetaFetches);

        $event->refresh()->forceFill(['status' => 'accepted', 'processed_at' => null, 'error_message' => null])->save();
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame('Recovered after vision checkpoint.', Message::query()->where('role', 'assistant')->value('content'));
        $this->assertSame(1, $visionCalls, 'Vision must not run again after durable checkpoint');
        $this->assertSame(2, $salesAttempts);
        $this->assertSame(1, $mediaMetaFetches, 'Media must not be redownloaded after durable checkpoint');
        $this->assertSame(0, Message::query()->where('metadata->outbound_media->kind', 'image')->count());
    }

    public function test_inbound_audio_ai_recovery_reuses_persisted_transcription_without_redownload(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Do you have this product available?',
            'provider_message_id' => 'wamid.IN.AUD.RECOVER',
            'delivery_status' => MessageDeliveryStatus::LocalOnly,
            'metadata' => [
                'source' => 'whatsapp_webhook',
                'from_audio_transcription' => true,
                'transcription' => [
                    'provider' => 'mock',
                    'language' => 'en',
                    'confidence' => 0.92,
                ],
                'inbound_media' => [
                    'kind' => 'audio',
                    'mime_type' => 'audio/ogg',
                    'provider_media_id' => 'media-aud-recover',
                ],
                'ai_error' => true,
                'ai_outcome' => 'timeout',
                'ai_retryable' => true,
            ],
        ]);

        $salesCalls = 0;
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt, string $userMessage = '', array $options = []) use (&$salesCalls) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                // Recovery must not re-run vision (no attachments on sales turn).
                if (isset($options['attachments']) && is_array($options['attachments']) && $options['attachments'] !== []) {
                    $this->fail('Recovery incorrectly re-invoked vision analysis.');
                }

                $salesCalls++;

                return new AiProviderResponse(text: 'Recovered media reply', provider: 'gemini');
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.AUD.RECOVER']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundAudioPayload('wamid.IN.AUD.RECOVER', 'media-aud-recover'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame('Recovered media reply', Message::query()->where('role', 'assistant')->value('content'));
        $this->assertSame(1, $salesCalls);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'media-aud-recover'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'fbcdn.net'));
    }

    public function test_customer_product_image_request_queues_outbound_image(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'MUG-1',
            'name' => 'Demo Mug',
            'description' => 'Ceramic mug',
            'is_active' => true,
        ]);

        $path = $business->id.'/products/'.$product->id.'/demo.jpg';
        Storage::disk(ProductImageService::DISK)->put($path, $this->tinyJpegBytes());
        $product->forceFill([
            'image_path' => $path,
            'image_mime' => 'image/jpeg',
        ])->save();

        $this->mockVisionAi('Here is Demo Mug from our catalog.');

        Http::fake([
            'graph.facebook.com/*/phone-media/media' => Http::response(['id' => 'wa-media-uploaded-1'], 200),
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.IMAGE']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundTextPayload('wamid.IN.PHOTO', 'Please send a photo of Demo Mug'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());

        $imageMessage = Message::query()
            ->where('role', 'assistant')
            ->where('metadata->outbound_media->kind', 'image')
            ->first();

        $this->assertNotNull($imageMessage);
        $this->assertSame($product->id, (int) data_get($imageMessage->metadata, 'outbound_media.product_id'));
        $this->assertSame('Here is Demo Mug from our catalog.', $imageMessage->content);
        $this->assertSame('Here is Demo Mug from our catalog.', data_get($imageMessage->metadata, 'outbound_media.caption'));
        $this->assertSame(MessageDeliveryStatus::Accepted, $imageMessage->delivery_status);
        $this->assertSame('wamid.OUT.IMAGE', $imageMessage->provider_message_id);
        $this->assertSame(1, collect(Http::recorded())->filter(
            fn ($pair) => str_contains($pair[0]->url(), '/phone-media/messages')
        )->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), '/phone-media/messages')
            && data_get($request->data(), 'type') === 'image'
            && data_get($request->data(), 'image.caption') === 'Here is Demo Mug from our catalog.');
    }

    public function test_missing_product_photo_notice_is_combined_into_the_assistant_reply(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop-missing-photo');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'MUG-1',
            'name' => 'Demo Mug',
            'description' => 'Ceramic mug',
            'is_active' => true,
        ]);

        $this->mockVisionAi('Here is Demo Mug from our catalog.');

        Http::fake([
            'graph.facebook.com/*/phone-media/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT.NOTICE']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundTextPayload('wamid.IN.PHOTO.MISSING', 'Please send a photo of Demo Mug'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertTrue((bool) data_get($assistant->metadata, 'product_image_missing'));
        $this->assertStringContainsString('Here is Demo Mug from our catalog.', (string) $assistant->content);
        $this->assertStringContainsString('a photo is not available yet', (string) $assistant->content);
        $this->assertSame(1, collect(Http::recorded())->filter(
            fn ($pair) => str_contains($pair[0]->url(), '/phone-media/messages')
        )->count());
        Http::assertSent(fn ($request) => str_contains($request->url(), '/phone-media/messages')
            && data_get($request->data(), 'type') === 'text'
            && str_contains((string) data_get($request->data(), 'text.body'), 'a photo is not available yet'));
    }

    public function test_product_image_outbound_rejects_cross_tenant_path(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-media');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-media');
        $connection = $this->connectWhatsApp($businessA, 'phone-a');

        $foreignPath = $businessB->id.'/products/99/secret.jpg';
        Storage::disk(ProductImageService::DISK)->put($foreignPath, $this->tinyJpegBytes());

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94770001111');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        $message = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Photo',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
            'metadata' => [
                'outbound_media' => [
                    'kind' => 'image',
                    'disk' => ProductImageService::DISK,
                    'path' => $foreignPath,
                    'mime' => 'image/jpeg',
                    'product_id' => 99,
                    'caption' => 'Secret',
                ],
            ],
        ]);

        Http::fake();

        $result = app(WhatsAppOutboundDispatcher::class)
            ->dispatchNow($message->id);

        $this->assertTrue(in_array($result->delivery_status, [
            MessageDeliveryStatus::Failed,
            MessageDeliveryStatus::ActionRequired,
        ], true));
        $this->assertNull($result->provider_message_id);
        Http::assertNothingSent();
    }

    public function test_inbound_media_stays_tenant_scoped_on_disk(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectWhatsApp($business, 'phone-media');

        $asset = app(InboundMediaStorageService::class)->storeDownloaded([
            'business_id' => (int) $business->id,
            'platform_connection_id' => (int) $connection->id,
            'provider_media_id' => 'x',
            'mime' => 'image/jpeg',
            'bytes' => $this->tinyJpegBytes(),
        ]);

        $this->assertStringStartsWith($business->id.'/', $asset->path);
        $this->assertTrue(Storage::disk(InboundMediaStorageService::DISK)->exists($asset->path));
    }

    public function test_mime_normalization_strips_parameters_before_allow_list(): void
    {
        $storage = app(InboundMediaStorageService::class);

        $this->assertSame('audio/ogg', $storage->normalizeMimeType(' audio/ogg; codecs=opus '));
        $this->assertSame('image/jpeg', $storage->normalizeMimeType('IMAGE/JPEG; charset=binary'));
        $this->assertSame('audio', $storage->kindForMime('audio/ogg; codecs=opus'));
        $this->assertNull($storage->kindForMime('audio/flac; rate=44100'));
    }

    private function mockVisionAi(string $reply): void
    {
        $visionCalls = 0;
        $salesCalls = 0;
        $this->mockVisionAndSalesAi($reply, $reply, $visionCalls, $salesCalls);
    }

    /**
     * @param-out int $visionCalls
     * @param-out int $salesCalls
     */
    private function mockVisionAndSalesAi(
        string $interpretation,
        string $salesReply,
        int &$visionCalls,
        int &$salesCalls,
    ): void {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt, string $userMessage = '', array $options = []) use (
                $interpretation,
                $salesReply,
                &$visionCalls,
                &$salesCalls,
            ) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                $isVision = str_contains($systemPrompt, 'vision interpreter')
                    || (isset($options['attachments']) && is_array($options['attachments']) && $options['attachments'] !== []);

                if ($isVision) {
                    $visionCalls++;

                    return new AiProviderResponse(text: $interpretation, provider: 'gemini');
                }

                $salesCalls++;

                return new AiProviderResponse(text: $salesReply, provider: 'gemini');
            });
        $provider->shouldReceive('generate')->andReturn($salesReply);
        $this->app->instance(AIProviderInterface::class, $provider);
    }

    private function assertHandoverNoticeAccepted(Message $assistant, string $expectedProviderId): void
    {
        $assistant->refresh();
        $this->assertTrue((bool) data_get($assistant->metadata, 'handover_notice'));
        $this->assertSame(MessageDeliveryStatus::Accepted, $assistant->delivery_status);
        $this->assertSame($expectedProviderId, $assistant->provider_message_id);
        $this->assertNotNull($assistant->provider_accepted_at);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/phone-media/messages')
            && data_get($request->data(), 'text.body') === $assistant->content);
    }

    private function connectWhatsApp(Business $business, string $phoneNumberId)
    {
        $this->activateChatbot($business);

        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => $phoneNumberId,
            'display_name' => 'WA '.$phoneNumberId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'access_token' => 'EAAG-test-token',
                'phone_number_id' => $phoneNumberId,
            ],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeWebhookEvent(int $businessId, int $connectionId, array $payload): PlatformWebhookEvent
    {
        return PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'platform_connection_id' => $connectionId,
            'business_id' => $businessId,
            'dedupe_key' => 'whatsapp_business:'.uniqid('evt_', true),
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function inboundImagePayload(string $wamid, string $mediaId, ?string $caption = null): array
    {
        $image = ['id' => $mediaId, 'mime_type' => 'image/jpeg'];
        if ($caption !== null) {
            $image['caption'] = $caption;
        }

        return $this->inboundEnvelope($wamid, 'image', ['image' => $image]);
    }

    /**
     * @return array<string, mixed>
     */
    private function inboundAudioPayload(string $wamid, string $mediaId): array
    {
        return $this->inboundEnvelope($wamid, 'audio', [
            'audio' => ['id' => $mediaId, 'mime_type' => 'audio/ogg'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function inboundTextPayload(string $wamid, string $text): array
    {
        return $this->inboundEnvelope($wamid, 'text', [
            'text' => ['body' => $text],
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function inboundEnvelope(string $wamid, string $type, array $body): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '15550001111',
                            'phone_number_id' => 'phone-media',
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'Customer'],
                            'wa_id' => '94771112222',
                        ]],
                        'messages' => [array_merge([
                            'from' => '94771112222',
                            'id' => $wamid,
                            'timestamp' => (string) time(),
                            'type' => $type,
                        ], $body)],
                    ],
                ]],
            ]],
        ];
    }

    private function tinyJpegBytes(): string
    {
        $raw = base64_decode(
            '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAn/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAGcP//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAQUCf//EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQMBAT8Bf//EABQRAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQIBAT8Bf//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEABj8Cf//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAT8hf//Z'
        );

        return is_string($raw) ? $raw : 'JPEG';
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
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }
}
