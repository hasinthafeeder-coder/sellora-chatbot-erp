<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Attribution\Services\MetaPageLeadService;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingInboundProcessor;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookIngestService;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppInboundProcessor;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Meta webhook routing safety, rate limiting, and redelivery deduplication.
 */
class MetaWebhookSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => self::SECRET,
            'meta.webhook_verify_token' => 'verify-token-test',
            'meta.graph_version' => 'v21.0',
        ]);
    }

    public function test_signed_unsupported_object_is_acknowledged_without_persisting_or_processing(): void
    {
        Queue::fake();

        foreach (['permissions', 'user', 'application', 'WHATSAPP_BUSINESS_ACCOUNT'] as $object) {
            $this->postSigned(['object' => $object, 'entry' => [['id' => '1', 'changes' => []]]])
                ->assertOk()
                ->assertSee('EVENT_IGNORED');
        }

        $this->assertSame(0, PlatformWebhookEvent::query()->count());
        Queue::assertNotPushed(ProcessPlatformWebhookEvent::class);
    }

    public function test_signed_payload_without_object_is_not_routed_to_whatsapp(): void
    {
        Queue::fake();

        // Shaped like WhatsApp messages but without the object discriminator.
        $payload = $this->whatsAppMessagePayload('wamid.NO-OBJECT');
        unset($payload['object']);

        $this->postSigned($payload)->assertOk()->assertSee('EVENT_IGNORED');
        $this->postSigned(['object' => ['nested'], 'entry' => []])->assertOk()->assertSee('EVENT_IGNORED');

        $this->assertSame(0, PlatformWebhookEvent::query()->count());
        Queue::assertNotPushed(ProcessPlatformWebhookEvent::class);
    }

    public function test_unsupported_object_still_requires_a_valid_signature(): void
    {
        $raw = json_encode(['object' => 'permissions', 'entry' => []], JSON_THROW_ON_ERROR);

        $this->call('POST', route('integrations.meta.webhook.receive'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'wrong-secret'),
        ], $raw)->assertForbidden();

        $this->assertSame(0, PlatformWebhookEvent::query()->count());
    }

    public function test_supported_objects_are_still_accepted_and_dispatched(): void
    {
        Queue::fake();

        $this->postSigned($this->whatsAppMessagePayload('wamid.OK-1'))->assertOk()->assertSee('EVENT_RECEIVED');
        $this->postSigned([
            'object' => 'page',
            'entry' => [['id' => 'page-1', 'messaging' => [['message' => ['mid' => 'm_1', 'text' => 'hi']]]]],
        ])->assertOk()->assertSee('EVENT_RECEIVED');

        $this->assertSame(
            [PlatformIdentifier::WhatsappBusiness, PlatformIdentifier::FacebookMessenger],
            PlatformWebhookEvent::query()->orderBy('id')->get()->pluck('platform')->all(),
        );
        Queue::assertPushed(ProcessPlatformWebhookEvent::class, 2);
    }

    public function test_redelivery_is_deduplicated_and_only_requeued_while_unprocessed(): void
    {
        Queue::fake();
        $payload = $this->whatsAppMessagePayload('wamid.DUP-1');

        $this->postSigned($payload)->assertOk();
        $this->postSigned($payload)->assertOk();

        $this->assertSame(1, PlatformWebhookEvent::query()->count());
        // First accept + one requeue for the still-unprocessed event.
        Queue::assertPushed(ProcessPlatformWebhookEvent::class, 2);

        PlatformWebhookEvent::query()->update(['status' => 'processed', 'processed_at' => now()]);

        $this->postSigned($payload)->assertOk();

        $this->assertSame(1, PlatformWebhookEvent::query()->count());
        Queue::assertPushed(ProcessPlatformWebhookEvent::class, 2);
    }

    public function test_job_ignores_stored_event_whose_object_does_not_match_platform(): void
    {
        $this->mock(WhatsAppInboundProcessor::class, function ($mock): void {
            $mock->shouldNotReceive('processStatusesOnly');
            $mock->shouldNotReceive('processInboundMessages');
        });

        $payload = $this->whatsAppMessagePayload('wamid.LEGACY-1');
        $payload['object'] = 'permissions';

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'dedupe_key' => 'whatsapp_business:legacy-misrouted',
            'status' => 'failed',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        (new ProcessPlatformWebhookEvent($event->id))->handle(
            app(MetaWebhookIngestService::class),
            app(WhatsAppInboundProcessor::class),
            app(MetaPageMessagingInboundProcessor::class),
            app(MetaPageLeadService::class),
        );

        $event->refresh();
        $this->assertSame('ignored', $event->status);
        $this->assertNotNull($event->processed_at);
    }

    public function test_webhook_is_rate_limited_per_client_ip(): void
    {
        Queue::fake();
        config(['meta.webhook_rate_limit_per_minute' => 3]);

        for ($i = 1; $i <= 3; $i++) {
            $this->postSigned($this->whatsAppMessagePayload('wamid.RL-'.$i))->assertOk();
        }

        $this->postSigned($this->whatsAppMessagePayload('wamid.RL-4'))->assertStatus(429);
        $this->assertSame(3, PlatformWebhookEvent::query()->count());

        // Another client IP has its own budget.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.8.7'])
            ->postSigned($this->whatsAppMessagePayload('wamid.RL-5'))
            ->assertOk();
    }

    public function test_default_rate_limit_allows_burst_of_legitimate_deliveries(): void
    {
        Queue::fake();

        for ($i = 1; $i <= 50; $i++) {
            $this->postSigned($this->whatsAppMessagePayload('wamid.BURST-'.$i))->assertOk();
        }

        $this->assertSame(50, PlatformWebhookEvent::query()->count());
    }

    public function test_verify_challenge_still_works_under_throttle(): void
    {
        $this->get(route('integrations.meta.webhook.verify', [
            'hub_mode' => 'subscribe',
            'hub_verify_token' => 'verify-token-test',
            'hub_challenge' => 'challenge-123',
        ]))->assertOk()->assertSee('challenge-123');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSigned(array $payload): TestResponse
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', route('integrations.meta.webhook.receive'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, self::SECRET),
        ], $raw);
    }

    /**
     * @return array<string, mixed>
     */
    private function whatsAppMessagePayload(string $wamid): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-1',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => 'phone-unbound'],
                        'messages' => [[
                            'from' => '94771112222',
                            'id' => $wamid,
                            'timestamp' => (string) time(),
                            'type' => 'text',
                            'text' => ['body' => 'hello'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}
