<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformConversationResolver;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Models\WhatsAppMessageCost;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Chatbot\Services\WhatsAppMessageCostRecorder;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

class WhatsAppMessageCostTest extends TestCase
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
            'meta.whatsapp.customer_service_window_hours' => 24,
            'meta.whatsapp.fallback_template_name' => null,
        ]);
    }

    public function test_delivered_status_records_billable_pricing_for_the_owning_tenant(): void
    {
        [, $business] = $this->memberWithBusiness('Cost Shop A', 'cost-shop-a');
        $connection = $this->connectWhatsApp($business, 'phone-cost-a');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');

        $message = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_message_id' => 'wamid.COST.A',
            'provider_accepted_at' => now(),
        ]);

        $event = $this->makeWebhookEvent($business->id, $connection->id, $this->statusPayload(
            'phone-cost-a',
            'wamid.COST.A',
            'delivered',
            [
                'billable' => true,
                'pricing_model' => 'PMP',
                'type' => 'regular',
                'category' => 'service',
            ],
        ));

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $message->refresh();
        $this->assertSame(MessageDeliveryStatus::Delivered, $message->delivery_status);

        $cost = WhatsAppMessageCost::query()->where('provider_message_id', 'wamid.COST.A')->first();
        $this->assertNotNull($cost);
        $this->assertSame($business->id, (int) $cost->business_id);
        $this->assertSame($message->id, (int) $cost->message_id);
        $this->assertTrue($cost->billable);
        $this->assertSame('regular', $cost->pricing_type);
        $this->assertSame('service', $cost->pricing_category);
        $this->assertSame(1, WhatsAppMessageCost::query()->count());

        $replay = $this->makeWebhookEvent($business->id, $connection->id, $this->statusPayload(
            'phone-cost-a',
            'wamid.COST.A',
            'read',
            [
                'billable' => true,
                'pricing_model' => 'PMP',
                'type' => 'regular',
                'category' => 'service',
            ],
        ));
        app()->call([new ProcessPlatformWebhookEvent($replay->id), 'handle']);

        $this->assertSame(1, WhatsAppMessageCost::query()->count());
        $this->assertSame('read', WhatsAppMessageCost::query()->first()?->provider_status);
    }

    public function test_tenant_a_status_cannot_record_or_read_tenant_b_message_cost(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Cost Shop A', 'cost-iso-a');
        [$userB, $businessB] = $this->memberWithBusiness('Cost Shop B', 'cost-iso-b');
        $connectionA = $this->connectWhatsApp($businessA, 'phone-cost-iso-a');
        $connectionB = $this->connectWhatsApp($businessB, 'phone-cost-iso-b');

        $conversationB = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connectionB, '94770000002');
        $messageB = $conversationB->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Tenant B reply',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_message_id' => 'wamid.COST.B',
            'provider_accepted_at' => now(),
        ]);

        app(WhatsAppOutboundDispatcher::class)->applyProviderStatus(
            $connectionB,
            'wamid.COST.B',
            'delivered',
            null,
            [
                'billable' => true,
                'pricing_model' => 'PMP',
                'type' => 'regular',
                'category' => 'utility',
            ],
        );

        $this->assertSame(1, WhatsAppMessageCost::query()->where('business_id', $businessB->id)->count());

        $hijack = app(WhatsAppOutboundDispatcher::class)->applyProviderStatus(
            $connectionA,
            'wamid.COST.B',
            'delivered',
            null,
            [
                'billable' => true,
                'pricing_model' => 'PMP',
                'type' => 'regular',
                'category' => 'marketing',
            ],
        );

        $this->assertNull($hijack);
        $messageB->refresh();
        $this->assertSame(MessageDeliveryStatus::Delivered, $messageB->delivery_status);
        $this->assertSame('utility', WhatsAppMessageCost::query()->where('provider_message_id', 'wamid.COST.B')->value('pricing_category'));
        $this->assertSame(0, WhatsAppMessageCost::query()->where('business_id', $businessA->id)->count());

        $overviewA = app(WhatsAppMessageCostRecorder::class)->overviewForBusiness($businessA);
        $overviewB = app(WhatsAppMessageCostRecorder::class)->overviewForBusiness($businessB);
        $this->assertSame(0, $overviewA['recorded']);
        $this->assertSame(1, $overviewB['recorded']);
        $this->assertSame(1, $overviewB['billable']);

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('data-testid="whatsapp-cost-recorded">0', false)
            ->assertDontSee('utility — 1', false);

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertSee('data-testid="whatsapp-cost-recorded">1', false)
            ->assertSee('data-testid="whatsapp-cost-billable">1', false)
            ->assertSee('utility — 1', false);
    }

    public function test_free_tier_service_message_is_recorded_as_not_billable(): void
    {
        [, $business] = $this->memberWithBusiness('Cost Shop Free', 'cost-shop-free');
        $connection = $this->connectWhatsApp($business, 'phone-cost-free');
        $conversation = app(PlatformConversationResolver::class)
            ->findOrCreateForInbound($connection, '94771112222');

        $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'delivery_status' => MessageDeliveryStatus::Accepted,
            'provider_message_id' => 'wamid.COST.FREE',
            'provider_accepted_at' => now(),
        ]);

        app(WhatsAppOutboundDispatcher::class)->applyProviderStatus(
            $connection,
            'wamid.COST.FREE',
            'delivered',
            null,
            [
                'billable' => false,
                'pricing_model' => 'PMP',
                'type' => 'free_customer_service',
                'category' => 'service',
                'subtype' => 'free_tier',
            ],
        );

        $cost = WhatsAppMessageCost::query()->where('provider_message_id', 'wamid.COST.FREE')->first();
        $this->assertNotNull($cost);
        $this->assertFalse($cost->billable);
        $this->assertSame('free_tier', $cost->pricing_subtype);

        $overview = app(WhatsAppMessageCostRecorder::class)->overviewForBusiness($business);
        $this->assertSame(1, $overview['free']);
        $this->assertSame(0, $overview['billable']);
    }

    /**
     * @param  array<string, mixed>  $pricing
     * @return array<string, mixed>
     */
    private function statusPayload(string $phoneNumberId, string $wamid, string $status, array $pricing): array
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
                        'statuses' => [[
                            'id' => $wamid,
                            'status' => $status,
                            'timestamp' => (string) time(),
                            'recipient_id' => '94771112222',
                            'pricing' => $pricing,
                        ]],
                    ],
                ]],
            ]],
        ];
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
