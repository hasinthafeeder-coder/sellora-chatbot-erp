<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActivatesChatbot;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * One Meta delivery may carry several accounts: each part must reach only its own tenant.
 */
class MetaWebhookTenantRoutingTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    private int $outboundCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => self::SECRET,
            'meta.graph_version' => 'v21.0',
            'meta.http_timeout' => 10,
            'meta.whatsapp.customer_service_window_hours' => 24,
            'meta.whatsapp.fallback_template_name' => null,
            'meta.page_messaging.customer_service_window_hours' => 24,
        ]);

        $this->mockAi();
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
            'instagram' => [PlatformIdentifier::Instagram],
        ];
    }

    #[DataProvider('platforms')]
    public function test_one_delivery_with_two_tenants_routes_each_message_to_its_own_tenant(PlatformIdentifier $platform): void
    {
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');

        // The same customer writes to both shops.
        $this->postSigned($this->delivery($platform, [
            $this->entry($platform, '1001', [['customer-1', 'mid-a', 'Hello A']]),
            $this->entry($platform, '2002', [['customer-1', 'mid-b', 'Hello B']]),
        ]))->assertOk();

        $this->assertTenantReceivedOnly($connectionA, ['Hello A']);
        $this->assertTenantReceivedOnly($connectionB, ['Hello B']);

        $events = PlatformWebhookEvent::query()->orderBy('id')->get();
        $this->assertSame([$connectionA->business_id, $connectionB->business_id], $events->pluck('business_id')->all());
        $this->assertSame(['processed', 'processed'], $events->pluck('status')->all());
        $this->assertStringNotContainsString('Hello B', (string) json_encode($events[0]->payload));
        $this->assertStringNotContainsString('Hello A', (string) json_encode($events[1]->payload));

        // Each reply leaves through its own account with its own token.
        Http::assertSentCount(2);
        foreach ([['1001', 'token-a'], ['2002', 'token-b']] as [$accountId, $token]) {
            Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/{$accountId}/messages")
                && (str_contains((string) json_encode($request->headers()), $token)
                    || str_contains($request->url().$request->body(), $token)));
        }
    }

    public function test_two_whatsapp_numbers_inside_one_entry_are_routed_separately(): void
    {
        $platform = PlatformIdentifier::WhatsappBusiness;
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');

        $entry = $this->entry($platform, '1001', [['customer-1', 'mid-a1', 'First A']]);
        $entry['changes'][] = $this->entry($platform, '2002', [['customer-1', 'mid-b1', 'First B']])['changes'][0];
        $entry['changes'][] = $this->entry($platform, '1001', [['customer-1', 'mid-a2', 'Second A']])['changes'][0];

        $this->postSigned($this->delivery($platform, [$entry]))->assertOk();

        $this->assertTenantReceivedOnly($connectionA, ['First A', 'Second A']);
        $this->assertTenantReceivedOnly($connectionB, ['First B']);
    }

    #[DataProvider('platforms')]
    public function test_unknown_account_is_logged_and_ignored_while_known_tenant_is_processed(PlatformIdentifier $platform): void
    {
        $connection = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        Log::spy();

        // Unknown first: previously this hid the known tenant's message.
        $this->postSigned($this->delivery($platform, [
            $this->entry($platform, '9999', [['customer-9', 'mid-x', 'Hello stranger']]),
            $this->entry($platform, '1001', [['customer-1', 'mid-a', 'Hello A']]),
        ]))->assertOk();

        $this->assertTenantReceivedOnly($connection, ['Hello A']);
        $this->assertSame(1, Conversation::query()->count());
        $this->assertSame(0, Message::query()->where('content', 'Hello stranger')->count());

        $unknown = PlatformWebhookEvent::query()->whereNull('business_id')->sole();
        $this->assertSame('ignored', $unknown->status);
        $this->assertNull($unknown->platform_connection_id);
        Http::assertSentCount(1);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => $message === 'platform_webhook_ignored'
                && ($context['reason'] ?? null) === 'unknown_account'
                && in_array('9999', [$context['phone_number_id'] ?? null, $context['external_account_id'] ?? null], true))
            ->once();
    }

    #[DataProvider('platforms')]
    public function test_redelivered_batch_does_not_duplicate_messages_or_replies(PlatformIdentifier $platform): void
    {
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');
        $entryA = $this->entry($platform, '1001', [['customer-1', 'mid-a', 'Hello A']]);
        $entryB = $this->entry($platform, '2002', [['customer-1', 'mid-b', 'Hello B']]);

        $this->postSigned($this->delivery($platform, [$entryA, $entryB]))->assertOk();
        $this->postSigned($this->delivery($platform, [$entryA, $entryB]))->assertOk();
        $this->assertSame(2, PlatformWebhookEvent::query()->count());

        // Same message again, regrouped with a new one, so the event key differs.
        $this->postSigned($this->delivery($platform, [
            $entryB,
            $this->entry($platform, '2002', [['customer-1', 'mid-b2', 'More B']]),
        ]))->assertOk();

        $this->assertTenantReceivedOnly($connectionA, ['Hello A']);
        $this->assertTenantReceivedOnly($connectionB, ['Hello B', 'More B']);
        Http::assertSentCount(3);
    }

    #[DataProvider('platforms')]
    public function test_same_message_twice_in_one_delivery_is_processed_once(PlatformIdentifier $platform): void
    {
        $connection = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $entry = $this->entry($platform, '1001', [['customer-1', 'mid-a', 'Hello A'], ['customer-1', 'mid-a', 'Hello A']]);

        $this->postSigned($this->delivery($platform, [$entry, $entry]))->assertOk();

        $this->assertTenantReceivedOnly($connection, ['Hello A']);
        Http::assertSentCount(1);
    }

    #[DataProvider('platforms')]
    public function test_message_id_owned_by_another_tenant_is_skipped_without_touching_it(PlatformIdentifier $platform): void
    {
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');

        $this->postSigned($this->delivery($platform, [
            $this->entry($platform, '1001', [['customer-1', 'mid-shared', 'Hello A']]),
        ]))->assertOk();
        $before = Message::query()->orderBy('id')->get()->toArray();

        $this->postSigned($this->delivery($platform, [
            $this->entry($platform, '2002', [['customer-1', 'mid-shared', 'Hello B']]),
        ]))->assertOk();

        $this->assertSame($before, Message::query()->orderBy('id')->get()->toArray());
        $this->assertTenantReceivedOnly($connectionA, ['Hello A']);
        $this->assertSame(0, Conversation::query()->where('business_id', $connectionB->business_id)->count());
        Http::assertSentCount(1);
    }

    public function test_whatsapp_status_only_updates_messages_of_the_receiving_tenant(): void
    {
        $platform = PlatformIdentifier::WhatsappBusiness;
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');
        $messageA = $this->acceptedOutbound($connectionA, 'wamid.OUT-A');
        $messageB = $this->acceptedOutbound($connectionB, 'wamid.OUT-B');

        // Tenant A's account and an unknown account both name tenant B's message.
        $this->postSigned($this->delivery($platform, [
            $this->statusEntry('1001', 'wamid.OUT-B', 'read'),
            $this->statusEntry('9999', 'wamid.OUT-B', 'read'),
            $this->statusEntry('1001', 'wamid.OUT-A', 'delivered'),
        ]))->assertOk();

        $this->assertSame(MessageDeliveryStatus::Delivered, $messageA->refresh()->delivery_status);
        $this->assertSame(MessageDeliveryStatus::Accepted, $messageB->refresh()->delivery_status);
        $this->assertSame('ignored', PlatformWebhookEvent::query()->whereNull('business_id')->sole()->status);

        $this->postSigned($this->delivery($platform, [
            $this->statusEntry('2002', 'wamid.OUT-B', 'read'),
        ]))->assertOk();
        $this->assertSame(MessageDeliveryStatus::Read, $messageB->refresh()->delivery_status);
    }

    #[DataProvider('platforms')]
    public function test_mixed_event_stored_before_the_fix_is_split_instead_of_processed_for_one_tenant(PlatformIdentifier $platform): void
    {
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');

        $legacy = $this->storedEvent($connectionA, $this->delivery($platform, [
            $this->entry($platform, '1001', [['customer-1', 'mid-a', 'Hello A']]),
            $this->entry($platform, '2002', [['customer-1', 'mid-b', 'Hello B']]),
        ]));

        app()->call([new ProcessPlatformWebhookEvent($legacy->id), 'handle']);

        $this->assertSame('ignored', $legacy->refresh()->status);
        $this->assertSame(3, PlatformWebhookEvent::query()->count());
        $this->assertTenantReceivedOnly($connectionA, ['Hello A']);
        $this->assertTenantReceivedOnly($connectionB, ['Hello B']);
    }

    #[DataProvider('platforms')]
    public function test_stored_event_with_wrong_connection_follows_the_payload_account(PlatformIdentifier $platform): void
    {
        $connectionA = $this->connect($this->business('shop-a'), $platform, '1001', 'token-a');
        $connectionB = $this->connect($this->business('shop-b'), $platform, '2002', 'token-b');

        $event = $this->storedEvent($connectionA, $this->delivery($platform, [
            $this->entry($platform, '2002', [['customer-1', 'mid-b', 'Hello B']]),
        ]));

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $this->assertSame($connectionB->business_id, $event->refresh()->business_id);
        $this->assertSame(0, Conversation::query()->where('business_id', $connectionA->business_id)->count());
        $this->assertTenantReceivedOnly($connectionB, ['Hello B']);
    }

    public function test_large_batch_keys_fit_the_database_columns_and_still_deduplicate(): void
    {
        Queue::fake();
        $platform = PlatformIdentifier::WhatsappBusiness;
        $messages = [];
        for ($i = 0; $i < 50; $i++) {
            $messages[] = ['customer-'.$i, 'wamid.'.str_repeat('X', 50).$i, 'Message '.$i];
        }
        $payload = $this->delivery($platform, [$this->entry($platform, '1001', $messages)]);

        $this->postSigned($payload)->assertOk();
        $this->postSigned($payload)->assertOk();

        $event = PlatformWebhookEvent::query()->sole();
        $this->assertLessThanOrEqual(255, strlen((string) $event->dedupe_key));
        $this->assertLessThanOrEqual(255, strlen((string) $event->provider_event_id));
        $this->assertCount(50, data_get($event->payload, 'entry.0.changes.0.value.messages'));
    }

    /**
     * @param  list<string>  $expectedTexts
     */
    private function assertTenantReceivedOnly(PlatformConnection $connection, array $expectedTexts): void
    {
        $conversation = Conversation::query()->where('business_id', $connection->business_id)->sole();
        $this->assertSame($connection->id, $conversation->platform_connection_id);
        $this->assertSame(
            $expectedTexts,
            $conversation->messages()->where('role', 'customer')->orderBy('id')->pluck('content')->all(),
        );
        $this->assertSame(
            array_map(fn (string $text): string => 'Reply to: '.$text, $expectedTexts),
            $conversation->messages()->where('role', 'assistant')->orderBy('id')->pluck('content')->all(),
        );
    }

    private function mockAi(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt) {
            if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                return AiProviderTestResponses::notReadyExtraction();
            }

            $latest = Message::query()->where('role', 'customer')->orderByDesc('id')->value('content');

            return new AiProviderResponse(text: 'Reply to: '.$latest, provider: 'gemini');
        });
        $this->app->instance(AIProviderInterface::class, $provider);
    }

    private function business(string $slug): Business
    {
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, User::factory()->create(), 'member');

        return $business;
    }

    private function connect(Business $business, PlatformIdentifier $platform, string $accountId, string $token): PlatformConnection
    {
        $this->activateChatbot($business);

        return app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => $platform,
            'external_account_id' => $accountId,
            'display_name' => $accountId,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => $platform === PlatformIdentifier::WhatsappBusiness
                ? ['access_token' => $token, 'phone_number_id' => $accountId]
                : ['page_access_token' => $token, 'page_id' => $accountId],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);
    }

    private function acceptedOutbound(PlatformConnection $connection, string $providerMessageId): Message
    {
        return app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, 'customer-1')
            ->messages()
            ->create([
                'role' => 'assistant',
                'visibility' => MessageVisibility::Customer,
                'content' => 'Hi',
                'delivery_status' => MessageDeliveryStatus::Accepted,
                'provider_message_id' => $providerMessageId,
                'provider_accepted_at' => now(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function storedEvent(PlatformConnection $connection, array $payload): PlatformWebhookEvent
    {
        return PlatformWebhookEvent::query()->create([
            'platform' => $connection->platform,
            'platform_connection_id' => $connection->id,
            'business_id' => $connection->business_id,
            'dedupe_key' => $connection->platform->value.':legacy',
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    private function delivery(PlatformIdentifier $platform, array $entries): array
    {
        return ['object' => $platform->metaWebhookObject(), 'entry' => $entries];
    }

    /**
     * @param  list<array{string, string, string}>  $messages  sender, message id, text
     * @return array<string, mixed>
     */
    private function entry(PlatformIdentifier $platform, string $accountId, array $messages): array
    {
        if ($platform === PlatformIdentifier::WhatsappBusiness) {
            return [
                'id' => 'waba-shared',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['phone_number_id' => $accountId],
                        'messages' => array_map(fn (array $m): array => [
                            'from' => $m[0],
                            'id' => $m[1],
                            'type' => 'text',
                            'text' => ['body' => $m[2]],
                        ], $messages),
                    ],
                ]],
            ];
        }

        return [
            'id' => $accountId,
            'messaging' => array_map(fn (array $m): array => [
                'sender' => ['id' => $m[0]],
                'recipient' => ['id' => $accountId],
                'message' => ['mid' => $m[1], 'text' => $m[2]],
            ], $messages),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function statusEntry(string $phoneNumberId, string $wamid, string $status): array
    {
        return [
            'id' => 'waba-shared',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'metadata' => ['phone_number_id' => $phoneNumberId],
                    'statuses' => [['id' => $wamid, 'status' => $status]],
                ],
            ]],
        ];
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
}
