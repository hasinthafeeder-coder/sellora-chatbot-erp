<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Jobs\DispatchMetaPageOutboundMessage;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActivatesChatbot;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * Messenger / Instagram Page Messaging inbound → AI → outbound (connection-backed).
 *
 * These tests seed platform_connections directly and mock Graph HTTP.
 */
class MetaPageMessagingTest extends TestCase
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
            'meta.page_messaging.customer_service_window_hours' => 24,
        ]);
    }

    public function test_messenger_inbound_text_triggers_ai_reply_and_page_send_api(): void
    {
        [, $business] = $this->memberWithBusiness('Page Shop', 'page-shop');
        $connection = $this->connectPage(
            $business,
            PlatformIdentifier::FacebookMessenger,
            'page-100',
        );

        $this->mockAi('Thanks for messaging on Messenger.');

        Http::fake([
            'graph.facebook.com/*/page-100/messages' => Http::response([
                'recipient_id' => 'psid-1',
                'message_id' => 'mid.OUT.MESSENGER',
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            PlatformIdentifier::FacebookMessenger,
            $this->pageMessagingPayload('page-100', 'psid-1', 'mid.IN.MESSENGER', 'Hello Messenger'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $conversation = Conversation::query()
            ->where('business_id', $business->id)
            ->where('channel', PlatformIdentifier::FacebookMessenger->value)
            ->first();

        $this->assertNotNull($conversation);
        $this->assertSame('psid-1', $conversation->external_id);
        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());

        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertSame(MessageDeliveryStatus::Accepted, $assistant->delivery_status);
        $this->assertSame('mid.OUT.MESSENGER', $assistant->provider_message_id);
        $this->assertNotNull($assistant->provider_accepted_at);

        $event->refresh();
        $this->assertSame('processed', $event->status);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/page-100/messages')
                && data_get($request->data(), 'recipient.id') === 'psid-1'
                && data_get($request->data(), 'messaging_type') === 'RESPONSE'
                && data_get($request->data(), 'message.text') === 'Thanks for messaging on Messenger.';
        });
    }

    public function test_instagram_inbound_text_uses_same_page_messaging_pipeline(): void
    {
        [, $business] = $this->memberWithBusiness('IG Shop', 'ig-shop');
        $connection = $this->connectPage(
            $business,
            PlatformIdentifier::Instagram,
            'ig-biz-1',
            pageId: 'page-ig-1',
        );

        $this->mockAi('Thanks for messaging on Instagram.');

        Http::fake([
            'graph.facebook.com/*/page-ig-1/messages' => Http::response([
                'recipient_id' => 'igid-1',
                'message_id' => 'mid.OUT.IG',
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            PlatformIdentifier::Instagram,
            $this->pageMessagingPayload('ig-biz-1', 'igid-1', 'mid.IN.IG', 'Hello Instagram', object: 'instagram'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $conversation = Conversation::query()
            ->where('business_id', $business->id)
            ->where('channel', PlatformIdentifier::Instagram->value)
            ->first();

        $this->assertNotNull($conversation);
        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertSame(MessageDeliveryStatus::Accepted, $assistant->delivery_status);
        $this->assertSame('mid.OUT.IG', $assistant->provider_message_id);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/page-ig-1/messages')
            && ! str_contains($request->url(), '/ig-biz-1/messages'));
    }

    public function test_messenger_inbound_is_tenant_scoped_by_page_connection(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-msg');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-msg');

        $connectionA = $this->connectPage($businessA, PlatformIdentifier::FacebookMessenger, 'page-a');
        $this->connectPage($businessB, PlatformIdentifier::FacebookMessenger, 'page-b');

        $this->mockAi('Hello A');

        Http::fake([
            'graph.facebook.com/*/page-a/messages' => Http::response([
                'recipient_id' => 'psid-a',
                'message_id' => 'mid.OUT.A',
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $businessA->id,
            $connectionA->id,
            PlatformIdentifier::FacebookMessenger,
            $this->pageMessagingPayload('page-a', 'psid-a', 'mid.IN.A', 'Hi'),
        );

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Conversation::query()->where('business_id', $businessA->id)->count());
        $this->assertSame(0, Conversation::query()->where('business_id', $businessB->id)->count());
    }

    public function test_duplicate_messenger_mid_does_not_duplicate_customer_or_assistant(): void
    {
        [, $business] = $this->memberWithBusiness('Dup Shop', 'dup-shop');
        $connection = $this->connectPage($business, PlatformIdentifier::FacebookMessenger, 'page-dup');

        $this->mockAi('Once only');

        Http::fake([
            'graph.facebook.com/*/page-dup/messages' => Http::response([
                'recipient_id' => 'psid-dup',
                'message_id' => 'mid.OUT.DUP',
            ], 200),
        ]);

        $payload = $this->pageMessagingPayload('page-dup', 'psid-dup', 'mid.IN.DUP', 'Ping');

        $event1 = $this->makeWebhookEvent($business->id, $connection->id, PlatformIdentifier::FacebookMessenger, $payload);
        app()->call([new ProcessPlatformWebhookEvent($event1->id), 'handle']);

        $event2 = $this->makeWebhookEvent($business->id, $connection->id, PlatformIdentifier::FacebookMessenger, $payload);
        app()->call([new ProcessPlatformWebhookEvent($event2->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
    }

    /**
     * @return array<string, array{PlatformIdentifier}>
     */
    public static function pagePlatforms(): array
    {
        return [
            'messenger' => [PlatformIdentifier::FacebookMessenger],
            'instagram' => [PlatformIdentifier::Instagram],
        ];
    }

    #[DataProvider('pagePlatforms')]
    public function test_staff_takeover_while_the_ai_answers_stops_the_reply(PlatformIdentifier $platform): void
    {
        [$user, $business] = $this->memberWithBusiness('Takeover Shop', 'takeover-shop');
        $connection = $this->connectPage($business, $platform, 'page-1');
        $this->mockAi('Too late', fn () => $this->takeOver($user));
        Http::fake();

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $platform,
            $this->pageMessagingPayload('page-1', 'psid-1', 'mid.IN.1', 'Hi', $platform->metaWebhookObject()),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertCancelledByTakeover(Message::query()->where('role', 'assistant')->sole());
        $this->assertSame('Hi', Message::query()->where('role', 'customer')->sole()->content);
    }

    #[DataProvider('pagePlatforms')]
    public function test_staff_takeover_after_the_send_job_started_stops_the_reply(PlatformIdentifier $platform): void
    {
        [$user, $business] = $this->memberWithBusiness('Takeover Shop', 'takeover-shop');
        $reply = $this->queuedMessage($this->connectPage($business, $platform, 'page-1'));
        Http::fake();

        // Takeover only cancels queued messages; this one is already past that point.
        Message::updated(function (Message $message) use ($user): void {
            if ($message->delivery_status === MessageDeliveryStatus::Submitted) {
                $this->takeOver($user);
            }
        });

        app()->call([new DispatchMetaPageOutboundMessage($reply->id), 'handle']);

        $this->assertCancelledByTakeover($reply->fresh());
    }

    #[DataProvider('pagePlatforms')]
    public function test_manual_staff_reply_is_sent_after_takeover(PlatformIdentifier $platform): void
    {
        [$user, $business] = $this->memberWithBusiness('Takeover Shop', 'takeover-shop');
        $reply = $this->queuedMessage($this->connectPage($business, $platform, 'page-1'), automatic: false);
        $this->takeOver($user);
        Http::fake(['*' => Http::response(['recipient_id' => 'psid-1', 'message_id' => 'mid.OUT.STAFF'])]);

        app()->call([new DispatchMetaPageOutboundMessage($reply->id), 'handle']);

        $this->assertSame(MessageDeliveryStatus::Accepted, $reply->fresh()->delivery_status);
        Http::assertSentCount(1);
    }

    public function test_takeover_in_one_tenant_does_not_stop_another_tenants_reply(): void
    {
        $platform = PlatformIdentifier::FacebookMessenger;
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $replyA = $this->queuedMessage($this->connectPage($businessA, $platform, 'page-a'));
        $replyB = $this->queuedMessage($this->connectPage($businessB, $platform, 'page-b'));
        Http::fake(['*' => Http::response(['recipient_id' => 'psid-1', 'message_id' => 'mid.OUT.B'])]);

        app(HumanHandoverService::class)->takeOver($replyA->conversation, $userA);
        foreach ([$replyA, $replyB] as $reply) {
            app()->call([new DispatchMetaPageOutboundMessage($reply->id), 'handle']);
        }

        $this->assertSame(MessageDeliveryStatus::Cancelled, $replyA->fresh()->delivery_status);
        $this->assertSame(MessageDeliveryStatus::Accepted, $replyB->fresh()->delivery_status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/page-b/'));
    }

    private function takeOver(User $user): void
    {
        app(HumanHandoverService::class)->takeOver(Conversation::query()->sole(), $user);
    }

    private function assertCancelledByTakeover(Message $reply): void
    {
        $this->assertSame(ConversationStatus::Assigned, $reply->conversation->fresh()->status);
        $this->assertSame(MessageDeliveryStatus::Cancelled, $reply->delivery_status);
        $this->assertStringContainsString('human control', (string) $reply->delivery_error);
        Http::assertNothingSent();
    }

    private function queuedMessage(PlatformConnection $connection, bool $automatic = true): Message
    {
        $conversation = app(PlatformConversationResolver::class)->findOrCreateForInbound($connection, 'psid-1');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        return $conversation->messages()->create([
            'role' => $automatic ? 'assistant' : 'human',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Queued message',
            'auto_reply' => $automatic,
            'delivery_status' => MessageDeliveryStatus::Queued,
        ]);
    }

    private function mockAi(string $reply, ?Closure $onAnswer = null): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) use ($reply, $onAnswer) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                if ($onAnswer !== null) {
                    $onAnswer();
                }

                return new AiProviderResponse(
                    text: $reply,
                    provider: 'gemini',
                );
            });
        $provider->shouldReceive('generate')->andReturn($reply);
        $this->app->instance(AIProviderInterface::class, $provider);
    }

    public function test_customer_human_request_sends_handover_notice_on_messenger(): void
    {
        [, $business] = $this->memberWithBusiness('Handover Shop', 'handover-shop');
        $connection = $this->connectPage($business, PlatformIdentifier::FacebookMessenger, 'page-ho');

        Http::fake([
            'graph.facebook.com/*/page-ho/messages' => Http::response([
                'recipient_id' => 'psid-ho',
                'message_id' => 'mid.OUT.HO',
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            PlatformIdentifier::FacebookMessenger,
            $this->pageMessagingPayload('page-ho', 'psid-ho', 'mid.IN.HO', 'I want to speak to a human'),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $conversation = Conversation::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($conversation);
        $this->assertSame(ConversationStatus::NeedsHuman, $conversation->status);
        $notice = Message::query()->where('role', 'system')->where('visibility', MessageVisibility::Customer)->first();
        $this->assertNotNull($notice);
        $this->assertSame(MessageDeliveryStatus::Accepted, $notice->delivery_status);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/page-ho/messages'));
    }

    public function test_native_inbox_echo_takes_over_and_own_echo_is_ignored(): void
    {
        [, $business] = $this->memberWithBusiness('Echo Shop', 'echo-shop');
        $connection = $this->connectPage($business, PlatformIdentifier::FacebookMessenger, 'page-echo');
        $this->mockAi('Bot reply');
        Http::fake([
            'graph.facebook.com/*/page-echo/messages' => Http::response([
                'recipient_id' => 'psid-echo',
                'message_id' => 'mid.OUT.ECHO',
            ], 200),
        ]);

        $inbound = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            PlatformIdentifier::FacebookMessenger,
            $this->pageMessagingPayload('page-echo', 'psid-echo', 'mid.IN.ECHO', 'Hello'),
        );
        app()->call([new ProcessPlatformWebhookEvent($inbound->id), 'handle']);

        $ownEcho = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            PlatformIdentifier::FacebookMessenger,
            $this->echoPayload('page-echo', 'psid-echo', 'mid.OUT.ECHO', 'Bot reply'),
        );
        app()->call([new ProcessPlatformWebhookEvent($ownEcho->id), 'handle']);

        $this->assertSame(ConversationStatus::AiHandling, Conversation::query()->first()?->status);
        $this->assertSame(0, Message::query()->where('role', 'human')->count());

        $staffEcho = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            PlatformIdentifier::FacebookMessenger,
            $this->echoPayload('page-echo', 'psid-echo', 'mid.STAFF.ECHO', 'Staff here'),
        );
        app()->call([new ProcessPlatformWebhookEvent($staffEcho->id), 'handle']);

        $conversation = Conversation::query()->first();
        $this->assertSame(ConversationStatus::NeedsHuman, $conversation?->status);
        $this->assertSame('Staff here', Message::query()->where('role', 'human')->sole()->content);
    }

    public function test_attachment_inbound_hands_over_and_notifies_the_customer(): void
    {
        [, $business] = $this->memberWithBusiness('Media Shop', 'media-shop');
        $connection = $this->connectPage($business, PlatformIdentifier::Instagram, 'ig-media', pageId: 'page-media');

        Http::fake([
            'graph.facebook.com/*/page-media/messages' => Http::response([
                'recipient_id' => 'igid-media',
                'message_id' => 'mid.OUT.MEDIA',
            ], 200),
        ]);

        $payload = $this->pageMessagingPayload('ig-media', 'igid-media', 'mid.IN.MEDIA', '', object: 'instagram');
        $payload['entry'][0]['messaging'][0]['message'] = [
            'mid' => 'mid.IN.MEDIA',
            'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://example.test/image.jpg']]],
        ];

        $event = $this->makeWebhookEvent($business->id, $connection->id, PlatformIdentifier::Instagram, $payload);
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(ConversationStatus::NeedsHuman, Conversation::query()->first()?->status);
        $this->assertSame('[Customer sent an attachment]', Message::query()->where('role', 'customer')->sole()->content);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/page-media/messages'));
    }

    public function test_messenger_delivery_receipt_updates_only_the_owning_tenant(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-rcpt');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-rcpt');
        $connectionA = $this->connectPage($businessA, PlatformIdentifier::FacebookMessenger, 'page-a-rcpt');
        $connectionB = $this->connectPage($businessB, PlatformIdentifier::FacebookMessenger, 'page-b-rcpt');

        $conversationA = app(PlatformConversationResolver::class)->findOrCreateForInbound($connectionA, 'psid-a');
        $conversationB = app(PlatformConversationResolver::class)->findOrCreateForInbound($connectionB, 'psid-b');
        $messageA = $conversationA->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'A',
            'provider_message_id' => 'mid.A',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_accepted_at' => now(),
        ]);
        $messageB = $conversationB->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'B',
            'provider_message_id' => 'mid.B',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_accepted_at' => now(),
        ]);

        $event = $this->makeWebhookEvent(
            $businessA->id,
            $connectionA->id,
            PlatformIdentifier::FacebookMessenger,
            [
                'object' => 'page',
                'entry' => [[
                    'id' => 'page-a-rcpt',
                    'messaging' => [[
                        'sender' => ['id' => 'psid-a'],
                        'recipient' => ['id' => 'page-a-rcpt'],
                        'delivery' => ['mids' => ['mid.A', 'mid.B'], 'watermark' => now()->getTimestampMs()],
                    ]],
                ]],
            ],
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(MessageDeliveryStatus::Delivered, $messageA->fresh()->delivery_status);
        $this->assertSame(MessageDeliveryStatus::Accepted, $messageB->fresh()->delivery_status);
    }

    public function test_tenant_a_native_echo_does_not_touch_tenant_b(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-echo');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-echo');
        $connectionA = $this->connectPage($businessA, PlatformIdentifier::FacebookMessenger, 'page-a-echo');
        $connectionB = $this->connectPage($businessB, PlatformIdentifier::FacebookMessenger, 'page-b-echo');
        app(PlatformConversationResolver::class)->findOrCreateForInbound($connectionB, 'psid-b');

        $event = $this->makeWebhookEvent(
            $businessA->id,
            $connectionA->id,
            PlatformIdentifier::FacebookMessenger,
            $this->echoPayload('page-a-echo', 'psid-a', 'mid.STAFF.A', 'Hello from A'),
        );
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Conversation::query()->where('business_id', $businessA->id)->count());
        $this->assertSame(ConversationStatus::AiHandling, Conversation::query()->where('business_id', $businessB->id)->first()?->status);
        $this->assertSame(0, Message::query()->whereHas('conversation', fn ($q) => $q->where('business_id', $businessB->id))->count());
    }

    private function connectPage(Business $business, PlatformIdentifier $platform, string $accountId, ?string $pageId = null)
    {
        $this->activateChatbot($business);

        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => $platform,
            'external_account_id' => $accountId,
            'display_name' => $platform->label().' '.$accountId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => [
                'page_access_token' => 'EAAG-page-token',
                'page_id' => $pageId ?? $accountId,
            ],
            'provider_metadata' => [
                'page_id' => $pageId ?? $accountId,
            ],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function echoPayload(string $pageId, string $customerId, string $mid, string $text): array
    {
        return [
            'object' => 'page',
            'entry' => [[
                'id' => $pageId,
                'time' => time() * 1000,
                'messaging' => [[
                    'sender' => ['id' => $pageId],
                    'recipient' => ['id' => $customerId],
                    'timestamp' => time() * 1000,
                    'message' => [
                        'mid' => $mid,
                        'text' => $text,
                        'is_echo' => true,
                    ],
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeWebhookEvent(
        int $businessId,
        int $connectionId,
        PlatformIdentifier $platform,
        array $payload,
    ): PlatformWebhookEvent {
        return PlatformWebhookEvent::query()->create([
            'platform' => $platform,
            'platform_connection_id' => $connectionId,
            'business_id' => $businessId,
            'dedupe_key' => $platform->value.':'.uniqid('evt_', true),
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function pageMessagingPayload(
        string $pageId,
        string $senderId,
        string $mid,
        string $text,
        string $object = 'page',
    ): array {
        return [
            'object' => $object,
            'entry' => [[
                'id' => $pageId,
                'time' => time() * 1000,
                'messaging' => [[
                    'sender' => ['id' => $senderId],
                    'recipient' => ['id' => $pageId],
                    'timestamp' => time() * 1000,
                    'message' => [
                        'mid' => $mid,
                        'text' => $text,
                    ],
                ]],
            ]],
        ];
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
