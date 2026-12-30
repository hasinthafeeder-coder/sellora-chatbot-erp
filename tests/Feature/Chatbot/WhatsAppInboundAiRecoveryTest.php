<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Exceptions\WhatsAppInboundAiRetryableException;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * WhatsApp inbound AI recovery: inbound dedupe ≠ AI completion.
 */
class WhatsAppInboundAiRecoveryTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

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
            'meta.whatsapp.inbound_ai_job_max_tries' => 5,
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
        ]);
    }

    public function test_transient_ai_failure_after_inbound_persist_recovers_on_retry(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->assignPlan($business);
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $calls = 0;
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) use (&$calls) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                $calls++;
                if ($calls === 1) {
                    throw new AiGatewayException(
                        message: 'Gemini API network/timeout error: timed out',
                        outcome: AiRequestOutcome::Timeout,
                        retryable: true,
                        provider: 'gemini',
                    );
                }

                return new AiProviderResponse(text: 'Recovered reply', provider: 'gemini');
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT_RECOVER']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.RECOVER1', 'Hello'));

        try {
            $this->runWebhookJob($event->id);
            $this->fail('Expected WhatsAppInboundAiRetryableException');
        } catch (WhatsAppInboundAiRetryableException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
        }

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(0, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame(ConversationStatus::AiHandling, Conversation::query()->first()->status);

        $this->runWebhookJob($event->id);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame('Recovered reply', Message::query()->where('role', 'assistant')->value('content'));
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertTrue((bool) data_get(Message::query()->where('role', 'customer')->first()?->metadata, 'ai_recovered'));
    }

    public function test_duplicate_webhook_does_not_duplicate_inbound_or_assistant(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $this->mockAiAlways('Only once');

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT_DUP']],
            ], 200),
        ]);

        $payload = $this->inboundPayload('wamid.DUP1', 'Hi');
        $event1 = $this->makeWebhookEvent($business->id, $connection->id, $payload);
        $event2 = $this->makeWebhookEvent($business->id, $connection->id, $payload);

        $this->runWebhookJob($event1->id);
        $this->runWebhookJob($event2->id);

        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
    }

    public function test_concurrent_reentry_does_not_create_duplicate_assistant_or_billing(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->assignPlan($business);
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                return new AiProviderResponse(text: 'Single reply', provider: 'gemini');
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT_CONC']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.CONC1', 'Hi'));
        $this->runWebhookJob($event->id);

        // Re-enter after success (simulates overlapping retry / duplicate delivery).
        $event->refresh()->forceFill(['status' => 'accepted', 'processed_at' => null])->save();
        $this->runWebhookJob($event->id);

        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
    }

    public function test_failed_recovery_produces_no_billable_usage(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->assignPlan($business);
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API authentication/authorization failed (HTTP 401).',
                outcome: AiRequestOutcome::Authentication,
                retryable: false,
                httpStatus: 401,
                provider: 'gemini',
            ));
        $this->app->instance(AIProviderInterface::class, $provider);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.AUTHFAIL', 'Hi'));
        $this->runWebhookJob($event->id);

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(0, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(ConversationStatus::NeedsHuman, Conversation::query()->first()->status);
    }

    public function test_human_handover_suppresses_recovery(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');

        // Persist inbound as if AI previously failed.
        $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Need help',
            'provider_message_id' => 'wamid.HANDOVER1',
            'metadata' => [
                'source' => 'whatsapp_webhook',
                'ai_error' => true,
                'ai_outcome' => 'timeout',
                'ai_retryable' => true,
            ],
        ]);

        app(HumanHandoverService::class)->requestHandover(
            $conversation,
            HandoverReason::StaffTakeover,
        );

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldNotReceive('complete');
        $this->app->instance(AIProviderInterface::class, $provider);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundPayload('wamid.HANDOVER1', 'Need help'),
        );
        $this->runWebhookJob($event->id);

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
    }

    public function test_outbound_disabled_connection_suppresses_recovery_without_ai(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');
        $connection->outbound_enabled = false;
        $connection->save();

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'provider_message_id' => 'wamid.OUTBOUND_OFF',
            'metadata' => [
                'ai_error' => true,
                'ai_outcome' => 'timeout',
                'ai_retryable' => true,
            ],
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldNotReceive('complete');
        $this->app->instance(AIProviderInterface::class, $provider);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundPayload('wamid.OUTBOUND_OFF', 'Hello'),
        );
        $this->runWebhookJob($event->id);

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $customer = Message::query()->where('role', 'customer')->first();
        $this->assertTrue((bool) data_get($customer?->metadata, 'ai_suppressed'));
    }

    public function test_existing_assistant_is_not_regenerated_when_outbound_previously_failed(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $this->assignPlan($business);
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');
        $conversation->forceFill(['last_customer_inbound_at' => now()])->save();

        $customer = $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hi',
            'provider_message_id' => 'wamid.OUTBOUND_FAIL',
            'metadata' => ['source' => 'whatsapp_webhook'],
        ]);

        $assistant = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Already replied',
            'auto_reply' => true,
            'delivery_status' => MessageDeliveryStatus::Failed,
            'delivery_error' => 'Previous send failed',
            'metadata' => [
                'outcome' => 'success',
                'in_reply_to_message_id' => $customer->id,
                'provider' => 'gemini',
                'request_id' => 'req-existing',
            ],
        ]);

        app(AiUsageBillingService::class)
            ->recordSuccessfulAiReply($business, $assistant);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldNotReceive('complete');
        $this->app->instance(AIProviderInterface::class, $provider);

        Http::fake([
            'graph.facebook.com/*/phone-1/messages' => Http::response([
                'messages' => [['id' => 'wamid.OUT_RETRY_SEND']],
            ], 200),
        ]);

        $event = $this->makeWebhookEvent(
            $business->id,
            $connection->id,
            $this->inboundPayload('wamid.OUTBOUND_FAIL', 'Hi'),
        );
        $this->runWebhookJob($event->id);

        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
        $this->assertSame('Already replied', Message::query()->where('role', 'assistant')->value('content'));
    }

    public function test_permanent_failure_terminates_without_infinite_retry_throw(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API key is not configured.',
                outcome: AiRequestOutcome::Configuration,
                retryable: false,
                provider: 'gemini',
            ));
        $this->app->instance(AIProviderInterface::class, $provider);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.CONFIG', 'Hi'));

        // Must not throw — permanent failures end the job attempt cleanly.
        $this->runWebhookJob($event->id);

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(ConversationStatus::NeedsHuman, Conversation::query()->first()->status);
    }

    public function test_final_attempt_terminalizes_retryable_failure(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-1');

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API server error (HTTP 500).',
                outcome: AiRequestOutcome::ProviderError,
                retryable: true,
                httpStatus: 500,
                provider: 'gemini',
            ));
        $this->app->instance(AIProviderInterface::class, $provider);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->inboundPayload('wamid.FINAL', 'Hi'));

        config(['meta.whatsapp.inbound_ai_job_max_tries' => 1]);

        $this->runWebhookJob($event->id);

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(ConversationStatus::NeedsHuman, Conversation::query()->first()->status);
    }

    private function runWebhookJob(int $eventId): void
    {
        app()->call([new ProcessPlatformWebhookEvent($eventId), 'handle']);
    }

    private function mockAiAlways(string $reply): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) use ($reply) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                return new AiProviderResponse(text: $reply, provider: 'gemini');
            });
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

    private function assignPlan(Business $business): void
    {
        $plan = app(BillingPlanService::class)->createPlan([
            'code' => 'wa_rec_'.$business->slug,
            'name' => 'WA Recovery Plan',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => 100,
            'extra_unit_rate' => '1.00',
            'currency' => 'LKR',
        ]);

        app(BillingPlanService::class)->assignPlanToBusiness($business, $plan);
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
