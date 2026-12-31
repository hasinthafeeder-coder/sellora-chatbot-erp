<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Analytics\Services\TenantChatbotAnalyticsService;
use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationInboxService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

/**
 * T7b: a customer message saved while the chatbot is paused or not activated
 * marks the conversation for staff, without taking the chat away from the bot.
 */
class MissedWhilePausedTest extends TestCase
{
    use MocksAiProvider;
    use RefreshDatabase;

    private const CUSTOMER = '94771112222';

    private int $outboundCounter = 0;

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
            'sellora.notifications.order_lifecycle_outbound_enabled' => false,
        ]);

        Http::fake(function () {
            $id = 'out-'.(++$this->outboundCounter);

            return Http::response(['message_id' => $id, 'messages' => [['id' => $id]]], 200);
        });
    }

    /**
     * @return array<string, array{PlatformIdentifier, ?ChatbotStatus}>
     */
    public static function inactiveStates(): array
    {
        return [
            'whatsapp paused' => [PlatformIdentifier::WhatsappBusiness, ChatbotStatus::Paused],
            'whatsapp not activated' => [PlatformIdentifier::WhatsappBusiness, null],
            'messenger paused' => [PlatformIdentifier::FacebookMessenger, ChatbotStatus::Paused],
            'messenger not activated' => [PlatformIdentifier::FacebookMessenger, null],
        ];
    }

    #[DataProvider('inactiveStates')]
    public function test_paused_inbound_marks_the_chat_without_changing_its_status(PlatformIdentifier $platform, ?ChatbotStatus $status): void
    {
        [$user, $business] = $this->member('paused', $status);
        $connection = $this->connect($business, $platform, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);

        $this->receiveText($connection, 'in-1', 'Is this available?');

        $conversation = Conversation::query()->where('business_id', $business->id)->sole();
        $this->assertNotNull($conversation->missed_while_paused_at);
        $this->assertSame(ConversationStatus::AiHandling, $conversation->status);
        $this->assertFalse($conversation->needs_human);
        $this->assertSame('Is this available?', Message::query()->where('role', 'customer')->sole()->content);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('conversations', ['needs_human' => '1']))
            ->assertOk()
            ->assertSee('Missed while paused', false)
            ->assertSee(self::CUSTOMER, false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Missed while paused', false);
    }

    public function test_a_second_paused_message_keeps_the_first_missed_time(): void
    {
        $business = $this->member('twice', ChatbotStatus::Paused)[1];
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);

        $this->travelTo(now()->startOfSecond());
        $this->receiveText($connection, 'in-1', 'First');
        $first = Conversation::query()->sole()->missed_while_paused_at;

        $this->travel(5)->minutes();
        $this->receiveText($connection, 'in-2', 'Second');
        $this->receiveText($connection, 'in-1', 'First');

        $conversation = Conversation::query()->sole();
        $this->assertTrue($first->equalTo($conversation->missed_while_paused_at));
        $this->assertSame(2, Message::query()->where('role', 'customer')->count());
    }

    public function test_active_chatbot_does_not_mark_an_answered_chat(): void
    {
        $business = $this->member('active', ChatbotStatus::Active)[1];
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->mockAiProvider('Hello from the bot');

        $this->receiveText($connection, 'in-1', 'Hi');

        $this->assertNull(Conversation::query()->sole()->missed_while_paused_at);
    }

    public function test_chats_already_with_staff_are_not_marked_again(): void
    {
        $business = $this->member('staffed', ChatbotStatus::Paused)[1];
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $conversation = $this->conversation($connection);
        $conversation->forceFill([
            'status' => ConversationStatus::Assigned,
            'needs_human' => true,
        ])->save();
        $this->mockAiProvider('must not be used', times: 0);

        $this->receiveText($connection, 'in-1', 'Still waiting');

        $conversation->refresh();
        $this->assertNull($conversation->missed_while_paused_at);
        $this->assertTrue($conversation->needs_human);
        $this->assertSame(ConversationStatus::Assigned, $conversation->status);
    }

    public function test_a_resolved_chat_is_marked_and_stays_resolved(): void
    {
        $business = $this->member('resolved', ChatbotStatus::Paused)[1];
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $conversation = $this->conversation($connection);
        $conversation->forceFill([
            'status' => ConversationStatus::Resolved,
            'needs_human' => false,
            'resolved_at' => now(),
        ])->save();
        $this->mockAiProvider('must not be used', times: 0);

        $this->receiveText($connection, 'in-1', 'Are you there?');

        $conversation->refresh();
        $this->assertNotNull($conversation->missed_while_paused_at);
        $this->assertSame(ConversationStatus::Resolved, $conversation->status);
    }

    public function test_paused_image_and_unsupported_messages_are_marked(): void
    {
        $business = $this->member('media', ChatbotStatus::Paused)[1];
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);

        $this->receive($connection, $this->whatsAppPayload('acct-1', [
            'id' => 'img-1',
            'type' => 'image',
            'image' => ['id' => 'media-1', 'caption' => 'This one'],
        ]));

        $this->assertNotNull(Conversation::query()->sole()->missed_while_paused_at);

        $other = $this->member('sticker', ChatbotStatus::Paused)[1];
        $otherConnection = $this->connect($other, PlatformIdentifier::WhatsappBusiness, 'acct-2');
        $this->receive($otherConnection, $this->whatsAppPayload('acct-2', [
            'id' => 'stk-1',
            'type' => 'sticker',
            'sticker' => ['id' => 'sticker-1'],
        ]));

        $this->assertNotNull(
            Conversation::query()->where('business_id', $other->id)->sole()->missed_while_paused_at,
        );
        Http::assertNothingSent();
    }

    public function test_staff_reply_clears_the_marker(): void
    {
        [$user, $business] = $this->member('reply', ChatbotStatus::Paused);
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);
        $this->receiveText($connection, 'in-1', 'Hello?');
        $conversation = Conversation::query()->sole();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.reply', $conversation), ['content' => 'Staff here.'])
            ->assertRedirect(route('conversations.show', $conversation));

        $this->assertNull($conversation->fresh()->missed_while_paused_at);
        $this->assertSame('accepted', Message::query()->where('role', 'human')->sole()->delivery_status->value);
    }

    public function test_a_failed_staff_reply_leaves_the_marker(): void
    {
        [$user, $business] = $this->member('failed-reply', ChatbotStatus::Paused);
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $connection->forceFill(['outbound_enabled' => false])->save();
        $this->mockAiProvider('must not be used', times: 0);
        $this->receiveText($connection, 'in-1', 'Hello?');
        $conversation = Conversation::query()->sole();

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.reply', $conversation), ['content' => 'Staff here.'])
            ->assertRedirect();

        $this->assertNotNull($conversation->fresh()->missed_while_paused_at);
        $this->assertSame('action_required', Message::query()->where('role', 'human')->sole()->delivery_status->value);
    }

    public function test_resolve_and_return_to_ai_clear_the_marker(): void
    {
        [$user, $business] = $this->member('actions', ChatbotStatus::Paused);
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);

        $this->receiveText($connection, 'in-1', 'One');
        $resolved = Conversation::query()->sole();
        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.resolve', $resolved))
            ->assertRedirect();
        $this->assertNull($resolved->fresh()->missed_while_paused_at);
        $this->assertSame(ConversationStatus::Resolved, $resolved->fresh()->status);

        $second = $this->member('return-ai', ChatbotStatus::Paused);
        $secondConnection = $this->connect($second[1], PlatformIdentifier::WhatsappBusiness, 'acct-2');
        $this->receiveText($secondConnection, 'in-2', 'Two');
        $open = Conversation::query()->where('business_id', $second[1]->id)->sole();
        $this->assertSame(ConversationStatus::AiHandling, $open->status);

        $this->actingAs($second[0])
            ->withSession($this->businessSession($second[1]))
            ->post(route('conversations.resume-ai', $open))
            ->assertRedirect();

        $open->refresh();
        $this->assertNull($open->missed_while_paused_at);
        $this->assertSame(ConversationStatus::AiHandling, $open->status);
    }

    public function test_resumed_bot_answering_a_later_message_clears_the_marker(): void
    {
        [$user, $business] = $this->member('resume-bot', ChatbotStatus::Paused);
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);
        $this->receiveText($connection, 'in-1', 'While paused');

        $conversation = Conversation::query()->sole();
        $this->assertNotNull($conversation->missed_while_paused_at);

        ChatbotSetting::query()->where('business_id', $business->id)->update([
            'status' => ChatbotStatus::Active->value,
        ]);
        $this->mockAiProvider('Now I can answer');
        $this->receiveText($connection, 'in-2', 'After resume');

        $conversation->refresh();
        $this->assertNull($conversation->missed_while_paused_at);
        $this->assertSame(ConversationStatus::AiHandling, $conversation->status);
        $this->assertSame('Now I can answer', Message::query()->where('role', 'assistant')->sole()->content);

        $this->assertSame(0, app(ConversationInboxService::class)
            ->paginateForBusiness($business, ['needs_human' => '1'])
            ->total());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('conversations', ['needs_human' => '1']))
            ->assertOk()
            ->assertDontSee('Missed while paused', false);
    }

    public function test_attention_counts_include_missed_chats_and_stay_inside_the_tenant(): void
    {
        [$userA, $businessA] = $this->member('tenant-a', ChatbotStatus::Paused);
        [$userB, $businessB] = $this->member('tenant-b', ChatbotStatus::Active);
        $connectionA = $this->connect($businessA, PlatformIdentifier::WhatsappBusiness, 'acct-a');
        $connectionB = $this->connect($businessB, PlatformIdentifier::WhatsappBusiness, 'acct-b');

        $this->mockAiProvider('must not be used', times: 0);
        $this->receiveText($connectionA, 'in-a', 'Secret from A');

        $this->mockAiProvider('Reply for B');
        $this->receiveText($connectionB, 'in-b', 'Hello from B');

        $conversationA = Conversation::query()->where('business_id', $businessA->id)->sole();
        $conversationB = Conversation::query()->where('business_id', $businessB->id)->sole();
        $this->assertNotNull($conversationA->missed_while_paused_at);
        $this->assertNull($conversationB->missed_while_paused_at);

        $inbox = app(ConversationInboxService::class);
        $this->assertSame(1, $inbox->countsForBusiness($businessA)['needs_human']);
        $this->assertSame(0, $inbox->countsForBusiness($businessB)['needs_human']);
        $this->assertSame(1, $inbox->paginateForBusiness($businessA, ['needs_human' => '1'])->total());
        $this->assertSame(0, $inbox->paginateForBusiness($businessB, ['needs_human' => '1'])->total());

        $dashboardA = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $businessA,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
        );
        $dashboardB = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $businessB,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
        );
        $this->assertSame(1, $dashboardA['current']['awaiting_human']);
        $this->assertSame(0, $dashboardB['current']['awaiting_human']);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('conversations'))
            ->assertOk()
            ->assertDontSee('Secret from A', false)
            ->assertDontSee('Missed while paused', false);

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->get(route('conversations.show', $conversationA))
            ->assertForbidden();

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('conversations.reply', $conversationA), ['content' => 'Not yours'])
            ->assertForbidden();

        $this->assertNotNull($conversationA->fresh()->missed_while_paused_at);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Needs attention', false);
    }

    private function receiveText(PlatformConnection $connection, string $messageId, string $text): void
    {
        $accountId = (string) $connection->external_account_id;

        $this->receive($connection, $connection->platform === PlatformIdentifier::WhatsappBusiness
            ? $this->whatsAppPayload($accountId, ['id' => $messageId, 'type' => 'text', 'text' => ['body' => $text]])
            : [
                'object' => 'page',
                'entry' => [[
                    'id' => $accountId,
                    'time' => time() * 1000,
                    'messaging' => [[
                        'sender' => ['id' => self::CUSTOMER],
                        'recipient' => ['id' => $accountId],
                        'timestamp' => time() * 1000,
                        'message' => ['mid' => $messageId, 'text' => $text],
                    ]],
                ]],
            ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function receive(PlatformConnection $connection, array $payload): void
    {
        $event = PlatformWebhookEvent::query()->create([
            'platform' => $connection->platform,
            'platform_connection_id' => $connection->id,
            'business_id' => $connection->business_id,
            'dedupe_key' => $connection->platform->value.':'.uniqid('evt_', true),
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function whatsAppPayload(string $phoneNumberId, array $message): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => $phoneNumberId],
                        'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => self::CUSTOMER]],
                        'messages' => [array_merge(['from' => self::CUSTOMER, 'timestamp' => (string) time()], $message)],
                    ],
                ]],
            ]],
        ];
    }

    private function conversation(PlatformConnection $connection): Conversation
    {
        return app(PlatformConversationResolver::class)->findOrCreateForInbound($connection, self::CUSTOMER);
    }

    private function connect(Business $business, PlatformIdentifier $platform, string $accountId): PlatformConnection
    {
        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => $platform,
            'external_account_id' => $accountId,
            'display_name' => $accountId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => $platform === PlatformIdentifier::WhatsappBusiness
                ? ['access_token' => 'EAAG-test-token', 'phone_number_id' => $accountId]
                : ['page_access_token' => 'EAAG-page-token', 'page_id' => $accountId],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function member(string $slug, ?ChatbotStatus $status): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        if ($status !== null) {
            ChatbotSetting::query()->create(['business_id' => $business->id, 'status' => $status]);
        }

        return [$user, $business];
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
