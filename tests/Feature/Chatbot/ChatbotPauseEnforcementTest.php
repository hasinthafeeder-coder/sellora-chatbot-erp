<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Jobs\DispatchMetaPageOutboundMessage;
use App\Domain\Chatbot\Jobs\DispatchWhatsAppOutboundMessage;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Enums\FollowUpStatus;
use App\Domain\FollowUps\Jobs\ProcessDueConversationFollowUps;
use App\Domain\FollowUps\Models\ConversationFollowUp;
use App\Domain\FollowUps\Services\FollowUpSettingsService;
use App\Domain\Products\Services\ProductImageService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActivatesChatbot;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

/**
 * T2 — a paused or never-activated chatbot sends nothing automatically, however
 * far a reply already got. Inbound messages and manual staff replies still work.
 */
class ChatbotPauseEnforcementTest extends TestCase
{
    use ActivatesChatbot;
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
            'meta.whatsapp.inbound_ai_job_max_tries' => 5,
            'sellora.notifications.order_lifecycle_outbound_enabled' => true,
        ]);

        Http::fake(function () {
            $id = 'out-'.(++$this->outboundCounter);

            return Http::response(['message_id' => $id, 'messages' => [['id' => $id]]], 200);
        });
    }

    /**
     * @return array<string, array{PlatformIdentifier}>
     */
    public static function platforms(): array
    {
        return [
            'whatsapp' => [PlatformIdentifier::WhatsappBusiness],
            'messenger' => [PlatformIdentifier::FacebookMessenger],
        ];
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

    #[DataProvider('platforms')]
    public function test_active_chatbot_still_replies(PlatformIdentifier $platform): void
    {
        $connection = $this->connect($this->business('active', ChatbotStatus::Active), $platform, 'acct-1');
        $this->mockAiProvider('Hello from the bot');

        $this->receiveText($connection, 'in-1', 'Hi');

        $reply = Message::query()->where('role', 'assistant')->sole();
        $this->assertSame(MessageDeliveryStatus::Accepted, $reply->delivery_status);
        Http::assertSentCount(1);
    }

    #[DataProvider('inactiveStates')]
    public function test_inbound_is_saved_without_ai_or_reply(PlatformIdentifier $platform, ?ChatbotStatus $status): void
    {
        $connection = $this->connect($this->business('inactive', $status), $platform, 'acct-1');
        $this->mockAiProvider('must not be used', times: 0);

        $this->receiveText($connection, 'in-1', 'Is this available?');

        $customer = Message::query()->sole();
        $this->assertSame('customer', $customer->role);
        $this->assertSame('Is this available?', $customer->content);
        $this->assertSame('in-1', $customer->provider_message_id);
        $this->assertTrue((bool) data_get($customer->metadata, 'chatbot_not_active'));
        $this->assertFalse((bool) data_get($customer->metadata, 'chatbot_module_disabled'));
        $this->assertSame('processed', PlatformWebhookEvent::query()->sole()->status);
        Http::assertNothingSent();
    }

    #[DataProvider('inactiveStates')]
    public function test_manual_staff_reply_is_still_sent(PlatformIdentifier $platform, ?ChatbotStatus $status): void
    {
        [$user, $business] = $this->member('manual', $status);
        $conversation = $this->conversation($this->connect($business, $platform, 'acct-1'));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('conversations.reply', $conversation), ['content' => 'Staff here.'])
            ->assertRedirect(route('conversations.show', $conversation));

        $reply = Message::query()->where('role', 'human')->sole();
        $this->assertSame(MessageDeliveryStatus::Accepted, $reply->delivery_status);
        Http::assertSentCount(1);
    }

    public function test_inbound_image_is_saved_without_download_or_analysis(): void
    {
        foreach (['paused' => ChatbotStatus::Paused, 'never' => null] as $slug => $status) {
            $business = $this->business($slug, $status);
            $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-'.$slug);
            $this->mockAiProvider('must not be used', times: 0);

            $this->receive($connection, $this->whatsAppPayload('acct-'.$slug, [
                'id' => 'img-'.$slug,
                'type' => 'image',
                'image' => ['id' => 'media-'.$slug, 'caption' => 'Do you have this?'],
            ]));

            $customer = $this->messagesOf($business)->sole();
            $this->assertSame('Do you have this?', $customer->content);
            $this->assertSame('media-'.$slug, data_get($customer->metadata, 'provider_media_id'));
            $this->assertTrue((bool) data_get($customer->metadata, 'chatbot_not_active'));
        }

        Http::assertNothingSent();
    }

    #[DataProvider('platforms')]
    public function test_pausing_cancels_a_queued_reply_for_good(PlatformIdentifier $platform): void
    {
        $business = $this->business('queued', ChatbotStatus::Active);
        $queued = $this->queuedReply($this->conversation($this->connect($business, $platform, 'acct-1')));

        app(ChatbotControlCenterService::class)->pause($business);
        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);

        // A quick resume before the worker picks the job up must not revive it.
        $this->activateChatbot($business);
        $this->runSendJob($platform, $queued);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    #[DataProvider('inactiveStates')]
    public function test_send_job_rechecks_status_for_a_reply_that_is_still_queued(PlatformIdentifier $platform, ?ChatbotStatus $status): void
    {
        $business = $this->business('recheck', $status);
        $queued = $this->queuedReply($this->conversation($this->connect($business, $platform, 'acct-1')));

        $this->runSendJob($platform, $queued);

        $queued->refresh();
        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->delivery_status);
        $this->assertStringContainsString('paused or not activated', (string) $queued->delivery_error);
        Http::assertNothingSent();
    }

    #[DataProvider('platforms')]
    public function test_pause_after_the_job_marked_the_message_submitted_stops_the_send(PlatformIdentifier $platform): void
    {
        $business = $this->business('submitted', ChatbotStatus::Active);
        $queued = $this->queuedReply($this->conversation($this->connect($business, $platform, 'acct-1')));

        Message::updated(function (Message $message) use ($business): void {
            if ($message->delivery_status === MessageDeliveryStatus::Submitted) {
                $this->setPaused($business);
            }
        });

        $this->runSendJob($platform, $queued);

        $this->assertSame(ChatbotStatus::Paused, ChatbotSetting::query()->sole()->status);
        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    #[DataProvider('platforms')]
    public function test_pause_while_the_ai_is_answering_stops_the_reply(PlatformIdentifier $platform): void
    {
        $business = $this->business('mid-ai', ChatbotStatus::Active);
        $connection = $this->connect($business, $platform, 'acct-1');
        $this->mockAiProvider(function () use ($business): AiProviderResponse {
            $this->setPaused($business);

            return new AiProviderResponse(text: 'Too late', provider: 'gemini');
        });

        $this->receiveText($connection, 'in-1', 'Hi');

        $this->assertSame('Hi', Message::query()->where('role', 'customer')->sole()->content);
        $this->assertSame(
            MessageDeliveryStatus::Cancelled,
            Message::query()->where('role', 'assistant')->sole()->delivery_status,
        );
        Http::assertNothingSent();
    }

    #[DataProvider('platforms')]
    public function test_ai_retry_after_pause_keeps_one_customer_message_and_stays_silent(PlatformIdentifier $platform): void
    {
        $business = $this->business('retry', ChatbotStatus::Active);
        $connection = $this->connect($business, $platform, 'acct-1');
        $this->mockAiProvider(new AiGatewayException(
            message: 'timeout',
            outcome: AiRequestOutcome::Timeout,
            retryable: true,
        ));

        // Only WhatsApp defers handover, so keep the chat with the AI on both channels.
        try {
            $this->receiveText($connection, 'in-1', 'Hi');
            $this->fail('Expected the transient AI failure to be rethrown for a queue retry.');
        } catch (WhatsAppInboundAiRetryableException) {
            Conversation::query()->update(['status' => 'ai_handling', 'needs_human' => false]);
        }

        app(ChatbotControlCenterService::class)->pause($business);
        $this->mockAiProvider('must not be used', times: 0);
        $event = PlatformWebhookEvent::query()->sole();
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $customer = Message::query()->where('role', 'customer')->sole();
        $this->assertTrue((bool) data_get($customer->metadata, 'chatbot_not_active'));
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame('processed', $event->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_pause_during_image_upload_stops_the_image_send(): void
    {
        Storage::fake(ProductImageService::DISK);
        $business = $this->business('upload', ChatbotStatus::Active);
        $path = $business->id.'/product.jpg';
        Storage::disk(ProductImageService::DISK)->put($path, 'image-bytes');

        $queued = $this->queuedReply(
            $this->conversation($this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1')),
            ['outbound_media' => ['kind' => 'image', 'disk' => ProductImageService::DISK, 'path' => $path, 'mime' => 'image/jpeg']],
        );

        Http::swap(new Factory);
        Http::fake(function (Request $request) use ($business) {
            if (str_ends_with($request->url(), '/media')) {
                $this->setPaused($business);

                return Http::response(['id' => 'uploaded-1'], 200);
            }

            return Http::response(['messages' => [['id' => 'out-image']]], 200);
        });

        $this->runSendJob(PlatformIdentifier::WhatsappBusiness, $queued);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);
        $this->assertNull($queued->fresh()->provider_message_id);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/messages'));
    }

    public function test_follow_ups_are_not_scheduled_or_sent(): void
    {
        foreach (['paused' => ChatbotStatus::Paused, 'never' => null] as $slug => $status) {
            $business = $this->business($slug, $status);
            $this->enableFollowUps($business);
            $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-'.$slug);
            $this->conversation($connection, 'idle-customer')
                ->forceFill(['last_customer_inbound_at' => now()->subHours(3)])->save();
            $due = $this->dueFollowUp($this->conversation($connection));

            app()->call([new ProcessDueConversationFollowUps, 'handle']);

            $due->refresh();
            $this->assertSame(FollowUpStatus::Skipped, $due->status);
            $this->assertSame('chatbot_not_active', $due->cancel_reason);
            $this->assertNull($due->sent_message_id);
            $this->assertSame(1, ConversationFollowUp::query()->where('business_id', $business->id)->count());
        }

        $this->assertSame(0, Message::query()->count());
        Http::assertNothingSent();
    }

    public function test_one_tenants_status_never_affects_another(): void
    {
        $platform = PlatformIdentifier::WhatsappBusiness;
        $businessA = $this->business('tenant-a', ChatbotStatus::Active);
        $businessB = $this->business('tenant-b', ChatbotStatus::Active);
        $connectionA = $this->connect($businessA, $platform, 'acct-a');
        $connectionB = $this->connect($businessB, $platform, 'acct-b');
        $queuedA = $this->queuedReply($this->conversation($connectionA));
        $queuedB = $this->queuedReply($this->conversation($connectionB));
        foreach ([$businessA, $businessB] as $business) {
            $this->enableFollowUps($business);
        }
        $dueA = $this->dueFollowUp($this->conversation($connectionA, '94770000001'));
        $dueB = $this->dueFollowUp($this->conversation($connectionB, '94770000002'));

        app(ChatbotControlCenterService::class)->pause($businessA);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $queuedA->fresh()->delivery_status);
        $this->assertSame(MessageDeliveryStatus::Queued, $queuedB->fresh()->delivery_status);

        $this->runSendJob($platform, $queuedA);
        $this->runSendJob($platform, $queuedB);
        $this->assertSame(MessageDeliveryStatus::Accepted, $queuedB->fresh()->delivery_status);

        app()->call([new ProcessDueConversationFollowUps, 'handle']);
        $this->assertSame(FollowUpStatus::Skipped, $dueA->fresh()->status);
        $this->assertSame(FollowUpStatus::Sent, $dueB->fresh()->status);

        $this->mockAiProvider('Reply');
        $this->receiveText($connectionA, 'in-a', 'Hi A');
        $this->receiveText($connectionB, 'in-b', 'Hi B');

        $this->assertSame(1, $this->messagesOf($businessA)->where('role', 'customer')->count());
        $this->assertSame(0, $this->messagesOf($businessA)->whereNotNull('provider_accepted_at')->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/acct-a/'));
        // B: queued reply, follow-up and the new AI reply.
        Http::assertSentCount(3);
    }

    private function setPaused(Business $business): void
    {
        // Status only: proves the send path itself re-checks, without pause()'s bulk cancel.
        ChatbotSetting::query()->where('business_id', $business->id)->update(['status' => ChatbotStatus::Paused->value]);
    }

    private function runSendJob(PlatformIdentifier $platform, Message $message): void
    {
        $job = $platform === PlatformIdentifier::WhatsappBusiness
            ? new DispatchWhatsAppOutboundMessage($message->id)
            : new DispatchMetaPageOutboundMessage($message->id);

        app()->call([$job, 'handle']);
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

    private function conversation(PlatformConnection $connection, string $customer = self::CUSTOMER): Conversation
    {
        $conversation = app(PlatformConversationResolver::class)->findOrCreateForInbound($connection, $customer);
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        return $conversation;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function queuedReply(Conversation $conversation, array $metadata = []): Message
    {
        return $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Queued automatic reply',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
            'metadata' => $metadata,
        ]);
    }

    private function enableFollowUps(Business $business): void
    {
        app(FollowUpSettingsService::class)->update($business, [
            'is_enabled' => true,
            'delay_minutes' => 15,
            'max_follow_ups' => 1,
            'message_template' => 'Checking in.',
            'cancel_on_order' => true,
        ]);
    }

    private function dueFollowUp(Conversation $conversation): ConversationFollowUp
    {
        return ConversationFollowUp::query()->create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'sequence' => 1,
            'status' => FollowUpStatus::Scheduled->value,
            'scheduled_at' => now()->subMinute(),
            'idempotency_key' => 'followup-t2-'.$conversation->id,
        ]);
    }

    private function messagesOf(Business $business)
    {
        return Message::query()->whereHas('conversation', fn ($query) => $query->where('business_id', $business->id));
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

    private function business(string $slug, ?ChatbotStatus $status): Business
    {
        return $this->member($slug, $status)[1];
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function member(string $slug, ?ChatbotStatus $status): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        if ($status !== null) {
            ChatbotSetting::query()->create(['business_id' => $business->id, 'status' => $status]);
        }

        return [$user, $business];
    }
}
