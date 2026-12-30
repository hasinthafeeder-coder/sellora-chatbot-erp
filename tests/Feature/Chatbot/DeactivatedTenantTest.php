<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Jobs\DispatchMetaPageOutboundMessage;
use App\Domain\Chatbot\Jobs\DispatchWhatsAppOutboundMessage;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Enums\FollowUpStatus;
use App\Domain\FollowUps\Jobs\ProcessDueConversationFollowUps;
use App\Domain\FollowUps\Models\ConversationFollowUp;
use App\Domain\FollowUps\Services\FollowUpSettingsService;
use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActivatesChatbot;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

/**
 * T3 — a deactivated tenant gets no automatic replies, no follow-ups and no AI cost,
 * even when it is deactivated halfway through a job. Inbound messages are still saved.
 *
 * AI calls are counted here instead of with Mockery's times(): AiGateway catches every
 * Throwable, which would also hide Mockery's "called too often" exception.
 */
class DeactivatedTenantTest extends TestCase
{
    use ActivatesChatbot;
    use MocksAiProvider;
    use RefreshDatabase;

    private const CUSTOMER = '94771112222';

    /** @var list<string> */
    private array $aiCalls = [];

    private ?Closure $onMediaDownload = null;

    private int $outboundCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.graph_version' => 'v21.0',
            'meta.whatsapp.customer_service_window_hours' => 24,
            'meta.whatsapp.fallback_template_name' => null,
            'meta.page_messaging.customer_service_window_hours' => 24,
            'meta.whatsapp.inbound_ai_job_max_tries' => 5,
            'ai.vision_enabled' => true,
            'ai.transcription_driver' => 'gemini',
            'ai.gateway.max_retries' => 2,
            'ai.gateway.sleep_enabled' => false,
            'sellora.notifications.order_lifecycle_outbound_enabled' => true,
        ]);

        Storage::fake('inbound_chat_media');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'fbcdn.net')) {
                if ($this->onMediaDownload !== null) {
                    ($this->onMediaDownload)();
                }

                return Http::response(str_contains($request->url(), 'image') ? $this->jpegBytes() : 'OggS-fake-audio-bytes');
            }

            if (preg_match('#/media-(image|audio)$#', $request->url(), $matches) === 1) {
                return Http::response([
                    'url' => 'https://scontent.xx.fbcdn.net/v/'.$matches[1].'.bin',
                    'mime_type' => $matches[1] === 'image' ? 'image/jpeg' : 'audio/ogg',
                ]);
            }

            $id = 'out-'.(++$this->outboundCounter);

            return Http::response(['message_id' => $id, 'messages' => [['id' => $id]]]);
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
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function mediaMessages(): array
    {
        return [
            'image' => [['type' => 'image', 'image' => ['id' => 'media-image', 'caption' => 'Do you have this?']], 'Do you have this?'],
            'voice' => [['type' => 'audio', 'audio' => ['id' => 'media-audio']], '[Customer sent a voice message]'],
        ];
    }

    #[DataProvider('platforms')]
    public function test_text_is_saved_without_ai_or_reply(PlatformIdentifier $platform): void
    {
        $business = $this->business('gone');
        $connection = $this->connect($business, $platform, 'acct-1');
        $this->deactivate($business);
        $this->fakeAi();

        $this->receiveText($connection, 'in-1', 'Is this available?');

        $customer = Message::query()->sole();
        $this->assertSame('customer', $customer->role);
        $this->assertSame('Is this available?', $customer->content);
        $this->assertSame('in-1', $customer->provider_message_id);
        $this->assertSame('processed', PlatformWebhookEvent::query()->sole()->status);
        $this->assertSame([], $this->aiCalls);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('mediaMessages')]
    public function test_media_is_saved_without_download_or_ai(array $message, string $savedText): void
    {
        $business = $this->business('gone');
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->deactivate($business);
        $this->fakeAi();

        $this->receiveWhatsApp($connection, ['id' => 'in-1'] + $message);

        $customer = Message::query()->sole();
        $this->assertSame($savedText, $customer->content);
        $this->assertNotEmpty(data_get($customer->metadata, 'provider_media_id'));
        $this->assertSame([], $this->aiCalls);
        Http::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('mediaMessages')]
    public function test_active_tenant_media_does_reach_the_ai(array $message, string $textWithoutAi): void
    {
        $connection = $this->connect($this->business('active'), PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->fakeAi();

        $this->receiveWhatsApp($connection, ['id' => 'in-1'] + $message);

        // Control for the tests around it: media analysis, reply, order extraction.
        $this->assertSame(['answer', 'answer', 'extraction'], $this->aiCalls);
        $this->assertNotSame($textWithoutAi, Message::query()->where('role', 'customer')->sole()->content);
        $this->assertCount(1, $this->customerSends());
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('mediaMessages')]
    public function test_deactivation_during_media_download_stops_the_ai_call(array $message, string $savedText): void
    {
        $business = $this->business('mid-download');
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->fakeAi();
        $this->onMediaDownload = fn () => $this->deactivate($business);

        $this->receiveWhatsApp($connection, ['id' => 'in-1'] + $message);

        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame([], $this->aiCalls);
        $this->assertSame($savedText, Message::query()->where('role', 'customer')->sole()->content);
        $this->assertSame([], $this->customerSends());
    }

    #[DataProvider('platforms')]
    public function test_deactivation_while_the_ai_answers_stops_the_reply_and_order_extraction(PlatformIdentifier $platform): void
    {
        $business = $this->business('mid-reply');
        $connection = $this->connect($business, $platform, 'acct-1');
        $this->fakeAi(fn () => $this->deactivate($business));

        $this->receiveText($connection, 'in-1', 'Hi');

        $this->assertSame(['answer'], $this->aiCalls);
        $this->assertSame('Hi', Message::query()->where('role', 'customer')->sole()->content);
        $this->assertSame(
            MessageDeliveryStatus::Cancelled,
            Message::query()->where('role', 'assistant')->sole()->delivery_status,
        );
        Http::assertNothingSent();
    }

    public function test_deactivation_during_a_failed_ai_call_stops_every_retry(): void
    {
        $business = $this->business('retry');
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->fakeAi(function () use ($business): never {
            $this->deactivate($business);

            throw new AiGatewayException(message: 'timeout', outcome: AiRequestOutcome::Timeout, retryable: true);
        });

        try {
            $this->receiveText($connection, 'in-1', 'Hi');
            $this->fail('Expected the transient AI failure to be rethrown for a queue retry.');
        } catch (WhatsAppInboundAiRetryableException) {
            $this->assertSame(['answer'], $this->aiCalls);
        }

        $event = PlatformWebhookEvent::query()->sole();
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame(['answer'], $this->aiCalls);
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame('Hi', Message::query()->sole()->content);
        $this->assertSame(ConversationStatus::AiHandling, Conversation::query()->sole()->status);
        Http::assertNothingSent();
    }

    #[DataProvider('platforms')]
    public function test_queued_replies_stay_cancelled_after_reactivation(PlatformIdentifier $platform): void
    {
        $business = $this->business('queued');
        $queued = $this->queuedReply($this->conversation($this->connect($business, $platform, 'acct-1')));

        app(BusinessService::class)->deactivate($business);
        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);

        app(BusinessService::class)->activate($business);
        $this->runSendJob($platform, $queued);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    #[DataProvider('platforms')]
    public function test_send_job_itself_rechecks_the_business(PlatformIdentifier $platform): void
    {
        $business = $this->business('recheck');
        $queued = $this->queuedReply($this->conversation($this->connect($business, $platform, 'acct-1')));

        // Deactivated only after the job has already marked the message as submitted.
        Message::updated(function (Message $message) use ($business): void {
            if ($message->delivery_status === MessageDeliveryStatus::Submitted) {
                $this->deactivate($business);
            }
        });

        $this->runSendJob($platform, $queued);

        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame(MessageDeliveryStatus::Cancelled, $queued->fresh()->delivery_status);
        Http::assertNothingSent();
    }

    public function test_follow_ups_are_not_scheduled_or_sent(): void
    {
        $business = $this->business('follow-ups');
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->enableFollowUps($business);
        $this->conversation($connection, 'idle-customer')
            ->forceFill(['last_customer_inbound_at' => now()->subHours(3)])->save();
        $due = $this->dueFollowUp($this->conversation($connection));
        $this->deactivate($business);

        app()->call([new ProcessDueConversationFollowUps, 'handle']);

        $this->assertSame(FollowUpStatus::Skipped, $due->fresh()->status);
        $this->assertSame(1, ConversationFollowUp::query()->count());
        $this->assertSame(0, Message::query()->count());
        Http::assertNothingSent();
    }

    public function test_deactivating_one_tenant_never_affects_another(): void
    {
        $platform = PlatformIdentifier::WhatsappBusiness;
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $connectionA = $this->connect($businessA, $platform, 'acct-a');
        $connectionB = $this->connect($businessB, $platform, 'acct-b');
        $queuedA = $this->queuedReply($this->conversation($connectionA));
        $queuedB = $this->queuedReply($this->conversation($connectionB));
        $this->enableFollowUps($businessA);
        $this->enableFollowUps($businessB);
        $dueA = $this->dueFollowUp($this->conversation($connectionA, '94770000001'));
        $dueB = $this->dueFollowUp($this->conversation($connectionB, '94770000002'));
        $this->fakeAi();

        app(BusinessService::class)->deactivate($businessA);

        $this->assertSame(MessageDeliveryStatus::Cancelled, $queuedA->fresh()->delivery_status);
        $this->assertSame(MessageDeliveryStatus::Queued, $queuedB->fresh()->delivery_status);

        $this->runSendJob($platform, $queuedA);
        $this->runSendJob($platform, $queuedB);
        app()->call([new ProcessDueConversationFollowUps, 'handle']);
        $this->assertSame(FollowUpStatus::Skipped, $dueA->fresh()->status);
        $this->assertSame(FollowUpStatus::Sent, $dueB->fresh()->status);

        $this->receiveText($connectionA, 'in-a', 'Hi A');
        $this->assertSame([], $this->aiCalls);
        $this->receiveText($connectionB, 'in-b', 'Hi B');
        $this->assertSame(['answer', 'extraction'], $this->aiCalls);

        // B: queued reply, follow-up and the new AI reply. A: nothing.
        $sends = $this->customerSends();
        $this->assertCount(3, $sends);
        foreach ($sends as $url) {
            $this->assertStringContainsString('/acct-b/', $url);
        }
    }

    public function test_reactivated_tenant_answers_new_messages_only(): void
    {
        $business = $this->business('back');
        $connection = $this->connect($business, PlatformIdentifier::WhatsappBusiness, 'acct-1');
        $this->fakeAi();

        $this->deactivate($business);
        $this->receiveText($connection, 'in-1', 'While away');
        app(BusinessService::class)->activate($business->fresh());
        $this->receiveText($connection, 'in-2', 'Now back');

        $reply = Message::query()->where('role', 'assistant')->sole();
        $answered = Message::query()->findOrFail(data_get($reply->metadata, 'in_reply_to_message_id'));
        $this->assertSame('Now back', $answered->content);
        $this->assertSame(MessageDeliveryStatus::Accepted, $reply->delivery_status);
        $this->assertCount(1, $this->customerSends());
    }

    private function fakeAi(?Closure $onAnswer = null): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt) use ($onAnswer): AiProviderResponse {
            if ($this->isOrderExtractionPrompt($systemPrompt)) {
                $this->aiCalls[] = 'extraction';

                return $this->notReadyExtractionResponse();
            }

            $this->aiCalls[] = 'answer';
            if ($onAnswer !== null) {
                $onAnswer();
            }

            return new AiProviderResponse(text: 'Hello there', provider: 'gemini');
        });

        $this->bindMockedAiProvider($provider);
        $this->app->forgetInstance(AudioTranscriptionInterface::class);
    }

    /**
     * Status only: proves each step re-checks, without deactivate()'s bulk cancel.
     */
    private function deactivate(Business $business): void
    {
        Business::query()->whereKey($business->id)->update(['is_active' => false]);
    }

    /**
     * @return list<string>
     */
    private function customerSends(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/messages'))
            ->map(fn (array $pair): string => $pair[0]->url())
            ->values()
            ->all();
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
        if ($connection->platform === PlatformIdentifier::WhatsappBusiness) {
            $this->receiveWhatsApp($connection, ['id' => $messageId, 'type' => 'text', 'text' => ['body' => $text]]);

            return;
        }

        $accountId = (string) $connection->external_account_id;
        $this->receive($connection, [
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
     * @param  array<string, mixed>  $message
     */
    private function receiveWhatsApp(PlatformConnection $connection, array $message): void
    {
        $this->receive($connection, [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => $connection->external_account_id],
                        'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => self::CUSTOMER]],
                        'messages' => [['from' => self::CUSTOMER, 'timestamp' => (string) time()] + $message],
                    ],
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

    private function conversation(PlatformConnection $connection, string $customer = self::CUSTOMER): Conversation
    {
        $conversation = app(PlatformConversationResolver::class)->findOrCreateForInbound($connection, $customer);
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        return $conversation;
    }

    private function queuedReply(Conversation $conversation): Message
    {
        return $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Queued automatic reply',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Queued,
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
            'idempotency_key' => 'followup-t3-'.$conversation->id,
        ]);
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

    private function business(string $slug): Business
    {
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        $this->activateChatbot($business);

        return $business;
    }

    private function jpegBytes(): string
    {
        return (string) base64_decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAAA//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AN//Z',
            true,
        );
    }
}
