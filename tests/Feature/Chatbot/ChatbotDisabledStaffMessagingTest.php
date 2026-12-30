<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingOutboundDispatcher;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

/**
 * Stage 3 — approved Chatbot-disabled policy: staff keep authorized conversation
 * access and manual replies on WhatsApp and Messenger; AI replies, automatic
 * product images and follow-ups stay off and are rechecked before sending.
 */
class ChatbotDisabledStaffMessagingTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const ROLE = 'member';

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
            'meta.page_messaging.customer_service_window_hours' => 24,
        ]);
    }

    public function test_staff_can_open_inbox_and_conversation_but_not_ai_surfaces(): void
    {
        [$user, $business] = $this->memberWithBusiness('Inbox Off', 'inbox-off');
        $connection = $this->connectWhatsApp($business, 'phone-inbox');
        $this->disableChatbot($business);
        $conversation = $this->inboundWhatsApp($business, $connection, 'wamid.INBOX.1', 'Hi there');

        $this->asMember($user, $business)->get(route('conversations'))
            ->assertOk()
            ->assertDontSee('Open AI test chat');

        $this->asMember($user, $business)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Hi there')
            ->assertDontSee('Return to AI handling');

        $this->asMember($user, $business)->get(route('conversations.proof'))->assertForbidden();
        $this->asMember($user, $business)->post(route('conversations.resume-ai', $conversation))->assertForbidden();
    }

    public function test_whatsapp_manual_reply_is_sent_while_ai_stays_suppressed(): void
    {
        [$user, $business] = $this->memberWithBusiness('WA Staff', 'wa-staff');
        $connection = $this->connectWhatsApp($business, 'phone-staff');
        $this->disableChatbot($business);
        $this->forbidAi();

        Http::fake([
            'graph.facebook.com/*/phone-staff/messages' => Http::response(['messages' => [['id' => 'wamid.OUT.STAFF']]], 200),
        ]);

        $conversation = $this->inboundWhatsApp($business, $connection, 'wamid.IN.STAFF', 'Is this available?');
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        Http::assertNothingSent();

        $this->asMember($user, $business)->post(route('conversations.claim', $conversation))->assertRedirect();
        $this->asMember($user, $business)
            ->post(route('conversations.reply', $conversation), ['content' => 'Yes, it is in stock.'])
            ->assertRedirect(route('conversations.show', $conversation));

        $reply = Message::query()->where('role', 'human')->sole();
        $this->assertFalse((bool) $reply->auto_reply);
        $this->assertSame(MessageDeliveryStatus::Accepted, $reply->delivery_status);
        $this->assertSame('wamid.OUT.STAFF', $reply->provider_message_id);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'phone-staff/messages')
            && data_get($r->data(), 'text.body') === 'Yes, it is in stock.');
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
    }

    public function test_messenger_manual_reply_is_sent_while_ai_stays_suppressed(): void
    {
        [$user, $business] = $this->memberWithBusiness('Page Staff', 'page-staff');
        $connection = $this->connectPage($business, 'page-staff');
        $this->disableChatbot($business);
        $this->forbidAi();

        Http::fake([
            'graph.facebook.com/*/page-staff/messages' => Http::response(['recipient_id' => 'psid-staff', 'message_id' => 'mid.OUT.STAFF'], 200),
        ]);

        $event = $this->webhookEvent($business, $connection, PlatformIdentifier::FacebookMessenger, $this->pagePayload('page-staff', 'psid-staff', 'mid.IN.STAFF', 'Hello page'));
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $conversation = Conversation::query()
            ->where('business_id', $business->id)
            ->where('channel', PlatformIdentifier::FacebookMessenger->value)
            ->sole();
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        Http::assertNothingSent();

        $this->asMember($user, $business)
            ->post(route('conversations.reply', $conversation), ['content' => 'Staff here, how can I help?'])
            ->assertRedirect(route('conversations.show', $conversation));

        $reply = Message::query()->where('role', 'human')->sole();
        $this->assertSame(MessageDeliveryStatus::Accepted, $reply->delivery_status);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'page-staff/messages'));
    }

    public function test_queued_messenger_automated_reply_is_cancelled_before_send(): void
    {
        [, $business] = $this->memberWithBusiness('Page Queue', 'page-queue');
        $connection = $this->connectPage($business, 'page-queue');

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::FacebookMessenger->value,
            'external_id' => 'psid-queue',
            'platform_connection_id' => $connection->id,
            'status' => 'ai_handling',
            'last_customer_inbound_at' => now(),
        ]);
        $queued = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Automated product image caption',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
        ]);

        $this->disableChatbot($business);
        Http::fake();

        $result = app(MetaPageMessagingOutboundDispatcher::class)->dispatchNow($queued->id);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $result->delivery_status);
        Http::assertNothingSent();
    }

    public function test_staff_cannot_reach_another_tenants_conversation_with_chatbot_disabled(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Tenant A', 'tenant-a-staff');
        [, $businessB] = $this->memberWithBusiness('Tenant B', 'tenant-b-staff');
        $connectionB = $this->connectWhatsApp($businessB, 'phone-b');
        $this->disableChatbot($businessA);
        $this->disableChatbot($businessB);
        $conversationB = $this->inboundWhatsApp($businessB, $connectionB, 'wamid.B.1', 'Private B');

        Http::fake();

        $this->asMember($userA, $businessA)->get(route('conversations.show', $conversationB))
            ->assertStatus(403);
        $this->asMember($userA, $businessA)
            ->withHeader('X-Business-Id', (string) $businessB->id)
            ->post(route('conversations.reply', $conversationB), ['content' => 'leak', 'business_id' => $businessB->id])
            ->assertStatus(403);

        $this->assertSame(0, Message::query()->where('role', 'human')->count());
        Http::assertNothingSent();
    }

    private function inboundWhatsApp(Business $business, PlatformConnection $connection, string $wamid, string $text): Conversation
    {
        $event = $this->webhookEvent($business, $connection, PlatformIdentifier::WhatsappBusiness, [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => $connection->external_account_id],
                        'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => '94771112222']],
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
        ]);
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        return Conversation::query()
            ->where('business_id', $business->id)
            ->where('channel', PlatformIdentifier::WhatsappBusiness->value)
            ->sole();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookEvent(Business $business, PlatformConnection $connection, PlatformIdentifier $platform, array $payload): PlatformWebhookEvent
    {
        return PlatformWebhookEvent::query()->create([
            'platform' => $platform,
            'platform_connection_id' => $connection->id,
            'business_id' => $business->id,
            'dedupe_key' => $platform->value.':'.uniqid('evt_', true),
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function pagePayload(string $pageId, string $senderId, string $mid, string $text): array
    {
        return [
            'object' => 'page',
            'entry' => [[
                'id' => $pageId,
                'time' => time() * 1000,
                'messaging' => [[
                    'sender' => ['id' => $senderId],
                    'recipient' => ['id' => $pageId],
                    'timestamp' => time() * 1000,
                    'message' => ['mid' => $mid, 'text' => $text],
                ]],
            ]],
        ];
    }

    private function forbidAi(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldNotReceive('complete');
        $provider->shouldNotReceive('generate');
        $this->app->instance(AIProviderInterface::class, $provider);
    }

    private function connectWhatsApp(Business $business, string $phoneNumberId): PlatformConnection
    {
        $this->activateChatbot($business);

        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => $phoneNumberId,
            'display_name' => 'WA '.$phoneNumberId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'EAAG-test-token', 'phone_number_id' => $phoneNumberId],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    private function connectPage(Business $business, string $pageId): PlatformConnection
    {
        $this->activateChatbot($business);

        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => $pageId,
            'display_name' => 'Page '.$pageId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'EAAG-page-token', 'page_id' => $pageId],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    private function disableChatbot(Business $business): void
    {
        $admin = User::factory()->platformAdmin()->create();
        app(ModuleEntitlementService::class)->update($business, ['chatbot' => false], $admin);
    }

    private function asMember(User $user, Business $business): static
    {
        return $this->actingAs($user)->withSession([BusinessContext::SESSION_KEY => $business->id]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => $name, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, self::ROLE);

        return [$user, $business];
    }
}
