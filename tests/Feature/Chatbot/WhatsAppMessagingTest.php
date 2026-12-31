<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppMessagingWindow;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Jobs\DispatchWhatsAppOutboundMessage;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationAgentService;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * WhatsApp Cloud API inbound → AI → outbound delivery foundation.
 */
class WhatsAppMessagingTest extends TestCase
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
        ]);
    }

    public function test_inbound_text_triggers_one_ai_reply_and_queues_outbound_accept_not_delivered(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $this->mockAi('Thanks for messaging Sellora.');

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '94771112222', 'wa_id' => '94771112222']],
                'messages' => [['id' => 'wamid.OUT1']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.IN1', 'Hello'));

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());

        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertTrue($assistant->auto_reply);
        $this->assertSame(MessageDeliveryStatus::Accepted, $assistant->delivery_status);
        $this->assertSame('wamid.OUT1', $assistant->provider_message_id);
        $this->assertNull($assistant->delivered_at);

        // Replay same inbound id — no duplicate customer/assistant.
        $event2 = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.IN1', 'Hello'));
        app()->call([new ProcessPlatformWebhookEvent($event2->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
    }

    public function test_human_controlled_conversation_does_not_invoke_ai_or_outbound(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $provider->shouldNotReceive('generate');
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake();

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
        ])->save();

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.IN2', 'Need help'));
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        Http::assertNothingSent();
    }

    public function test_resolved_conversation_suppresses_ai(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $provider->shouldNotReceive('generate');
        $this->app->instance(AIProviderInterface::class, $provider);

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'status' => ConversationStatus::Resolved,
            'needs_human' => false,
            'resolved_at' => now(),
        ])->save();

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.IN3', 'Hello again'));
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
    }

    public function test_outbound_disabled_connection_cannot_send(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $connection->outbound_enabled = false;
        $connection->save();

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        Http::fake();

        $reply = app(ConversationAgentService::class)->addHumanReply(
            $conversation,
            $user,
            'We still cannot send this.',
        );

        $this->assertSame(MessageDeliveryStatus::ActionRequired, $reply->delivery_status);
        Http::assertNothingSent();
    }

    public function test_status_webhook_updates_correct_message_without_marking_delivered_on_accept(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');

        $message = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_message_id' => 'wamid.OUTSTATUS',
            'provider_accepted_at' => now(),
        ]);

        app(WhatsAppOutboundDispatcher::class)->applyProviderStatus($connection, 'wamid.OUTSTATUS', 'sent');
        $message->refresh();
        $this->assertSame(MessageDeliveryStatus::Sent, $message->delivery_status);
        $this->assertNull($message->delivered_at);

        app(WhatsAppOutboundDispatcher::class)->applyProviderStatus($connection, 'wamid.OUTSTATUS', 'delivered');
        $message->refresh();
        $this->assertSame(MessageDeliveryStatus::Delivered, $message->delivery_status);
        $this->assertNotNull($message->delivered_at);

        app(WhatsAppOutboundDispatcher::class)->applyProviderStatus($connection, 'wamid.OUTSTATUS', 'read');
        $message->refresh();
        $this->assertSame(MessageDeliveryStatus::Read, $message->delivery_status);
    }

    public function test_closed_service_window_without_template_blocks_freeform_send(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'last_customer_inbound_at' => now()->subDays(2),
        ])->save();

        Http::fake();

        $reply = app(ConversationAgentService::class)->addHumanReply($conversation, $user, 'Late reply');

        $this->assertSame(MessageDeliveryStatus::ActionRequired, $reply->delivery_status);
        $this->assertStringContainsString('service window is closed', (string) $reply->delivery_error);
        Http::assertNothingSent();
    }

    public function test_configured_window_cannot_exceed_twenty_four_hours(): void
    {
        config(['meta.whatsapp.customer_service_window_hours' => 48]);

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-window-cap');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill([
            'last_customer_inbound_at' => now()->subHours(25),
        ])->save();

        Http::fake();

        $reply = app(ConversationAgentService::class)->addHumanReply($conversation, $user, 'Still here?');

        $this->assertSame(24, app(WhatsAppMessagingWindow::class)->hours());
        $this->assertSame(MessageDeliveryStatus::ActionRequired, $reply->delivery_status);
        $this->assertStringContainsString('service window is closed', (string) $reply->delivery_error);
        Http::assertNothingSent();
    }

    public function test_ambiguous_submitted_state_is_not_blindly_retried(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        $message = $conversation->messages()->create([
            'role' => 'human',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Maybe sent',
            'delivery_status' => MessageDeliveryStatus::Submitted,
            'dispatch_attempted_at' => now(),
        ]);

        Http::fake();

        $result = app(WhatsAppOutboundDispatcher::class)->dispatchNow($message->id);
        $this->assertSame(MessageDeliveryStatus::ActionRequired, $result->delivery_status);
        Http::assertNothingSent();
    }

    public function test_internal_notes_are_never_dispatched(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        Http::fake();

        $note = app(ConversationAgentService::class)->addInternalNote($conversation, $user, 'Private staff note');
        $this->assertSame(MessageVisibility::Internal, $note->visibility);
        $this->assertNull($note->delivery_status);
        Http::assertNothingSent();
    }

    public function test_takeover_cancels_queued_auto_replies(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');

        $queued = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Pending auto',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
        ]);

        app(HumanHandoverService::class)->requestHandover(
            $conversation,
            HandoverReason::StaffTakeover,
            $user,
        );

        $queued->refresh();
        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->delivery_status);
    }

    public function test_provider_error_messages_do_not_leak_tokens(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'error' => [
                    'message' => 'Invalid OAuth access token EAAGSECRETTOKEN123',
                    'code' => 190,
                ],
            ], 401),
        ]);

        $reply = app(ConversationAgentService::class)->addHumanReply($conversation, $user, 'Hi');
        $this->assertSame(MessageDeliveryStatus::Failed, $reply->delivery_status);
        $this->assertStringNotContainsString('EAAGSECRETTOKEN123', (string) $reply->delivery_error);
        $this->assertStringContainsString('[redacted-token]', (string) $reply->delivery_error);
    }

    public function test_cross_tenant_inbound_maps_only_to_owning_connection(): void
    {
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $connectionA = $this->connectWhatsApp($businessA, 'phone-a');
        $this->connectWhatsApp($businessB, 'phone-b');

        $this->mockAi('Reply A');
        Http::fake([
            'graph.facebook.com/*/phone-a/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUTA']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent($businessA->id, $connectionA->id, $this->inboundPayload(
            'wamid.INA',
            'Hi A',
            phoneNumberId: 'phone-a',
        ));

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $conversation = Conversation::query()->where('business_id', $businessA->id)->first();
        $this->assertNotNull($conversation);
        $this->assertSame(0, Conversation::query()->where('business_id', $businessB->id)->where('channel', 'whatsapp_business')->count());
    }

    public function test_queue_job_is_dispatched_for_async_outbound(): void
    {
        Queue::fake();

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        app(ConversationAgentService::class)->addHumanReply($conversation, $user, 'Async please');

        Queue::assertPushed(DispatchWhatsAppOutboundMessage::class);
    }

    public function test_http_webhook_to_ai_reply_to_outbound_accept_end_to_end(): void
    {
        config([
            'meta.app_secret' => 'test-app-secret',
            'meta.webhook_verify_token' => 'verify-token-test',
        ]);

        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->connectWhatsApp($business, 'phone-1');
        $this->mockAi('Thanks via WhatsApp Cloud API.');

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.OUT_E2E']],
            ], 200),
        ]);

        $payload = $this->inboundPayload('wamid.IN_E2E', 'Hello Cloud API');
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $raw, 'test-app-secret');

        $this->call(
            'POST',
            route('integrations.meta.webhook.receive'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
            ],
            $raw
        )
            ->assertOk()
            ->assertSee('EVENT_RECEIVED', false);

        $this->assertSame(1, PlatformWebhookEvent::query()->count());
        $this->assertSame('processed', PlatformWebhookEvent::query()->first()->status);
        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $assistant = Message::query()->where('role', 'assistant')->first();
        $this->assertNotNull($assistant);
        $this->assertSame(MessageDeliveryStatus::Accepted, $assistant->delivery_status);
        $this->assertSame('wamid.OUT_E2E', $assistant->provider_message_id);
    }

    public function test_outbound_expired_credentials_mark_failed_without_retry_loop(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'error' => [
                    'message' => 'Session has expired',
                    'code' => 190,
                    'error_subcode' => 463,
                ],
            ], 401),
        ]);

        $reply = app(ConversationAgentService::class)->addHumanReply($conversation, $user, 'Still there?');
        $this->assertSame(MessageDeliveryStatus::Failed, $reply->delivery_status);
        $this->assertStringContainsString('rejected the send', (string) $reply->delivery_error);
    }

    public function test_outbound_timeout_marks_action_required(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $reply = app(ConversationAgentService::class)->addHumanReply($conversation, $user, 'Ping');
        $this->assertSame(MessageDeliveryStatus::ActionRequired, $reply->delivery_status);
    }

    private function mockAi(string $reply): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) use ($reply) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                return new AiProviderResponse(
                    text: $reply,
                    provider: 'gemini',
                );
            });
        $provider->shouldReceive('generate')->andReturn($reply);
        $this->app->instance(AIProviderInterface::class, $provider);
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
    private function inboundPayload(string $wamid, string $text, string $phoneNumberId = 'phone-1'): array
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
                            'phone_number_id' => $phoneNumberId,
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'Customer'],
                            'wa_id' => '94771112222',
                        ]],
                        'messages' => [[
                            'from' => '94771112222',
                            'id' => $wamid,
                            'timestamp' => (string) time(),
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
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
