<?php

namespace Tests\Feature\Attribution;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Attribution\Models\ConversationAttribution;
use App\Domain\Attribution\Models\MetaPageLead;
use App\Domain\Attribution\Models\OrderAttribution;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class MetaFirstContactAttributionTest extends TestCase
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
            'meta.page_messaging.customer_service_window_hours' => 24,
        ]);
    }

    public function test_whatsapp_webhook_saves_first_referral_and_links_the_order(): void
    {
        [$user, $business] = $this->memberWithBusiness('WA Ads', 'wa-ads');
        $connection = $this->connectWhatsApp($business, 'phone-ads');
        $this->mockAi('Thanks for the ad click.');
        $this->fakeWhatsAppSend('phone-ads');

        $this->process($connection, $this->whatsappReferralPayload(
            'phone-ads',
            '94771110001',
            'wamid.IN.AD1',
            'Hello from ad',
            'clid-first',
            'ad-111',
        ));

        $conversation = Conversation::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($conversation);
        $attribution = ConversationAttribution::query()->where('conversation_id', $conversation->id)->first();
        $this->assertNotNull($attribution);
        $this->assertSame('clid-first', $attribution->ctwa_clid);
        $this->assertSame('ad-111', $attribution->source_id);

        $this->process($connection, $this->whatsappReferralPayload(
            'phone-ads',
            '94771110001',
            'wamid.IN.AD2',
            'Second click',
            'clid-second',
            'ad-222',
        ));

        $this->assertSame(1, ConversationAttribution::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame('clid-first', $attribution->fresh()->ctwa_clid);

        $order = $this->createDraftOrder($business, $user, $conversation, 'WA-ATTR');
        $link = OrderAttribution::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($link);
        $this->assertSame($attribution->id, $link->conversation_attribution_id);
    }

    public function test_paused_whatsapp_chatbot_still_saves_referral(): void
    {
        [, $business] = $this->memberWithBusiness('Paused Ads', 'paused-ads');
        $connection = $this->connectWhatsApp($business, 'phone-paused');
        ChatbotSetting::query()->where('business_id', $business->id)->update([
            'status' => ChatbotStatus::Paused,
        ]);

        $this->process($connection, $this->whatsappReferralPayload(
            'phone-paused',
            '94771110002',
            'wamid.IN.PAUSED',
            'Still save me',
            'clid-paused',
            'ad-paused',
        ));

        $this->assertSame('clid-paused', ConversationAttribution::query()->value('ctwa_clid'));
        $this->assertSame(0, Conversation::query()->first()?->messages()->where('role', 'assistant')->count());
    }

    public function test_messenger_and_instagram_ads_referrals_are_saved_on_first_contact(): void
    {
        [, $messengerBusiness] = $this->memberWithBusiness('Msg Ads', 'msg-ads');
        $messenger = $this->connectPage($messengerBusiness, PlatformIdentifier::FacebookMessenger, 'page-ads');
        $this->mockAi('Messenger reply');
        Http::fake([
            'graph.facebook.com/*/page-ads/messages' => Http::response([
                'recipient_id' => 'psid-ads',
                'message_id' => 'mid.OUT.ADS',
            ], 200),
        ]);

        $this->process($messenger, [
            'object' => 'page',
            'entry' => [[
                'id' => 'page-ads',
                'messaging' => [[
                    'sender' => ['id' => 'psid-ads'],
                    'recipient' => ['id' => 'page-ads'],
                    'timestamp' => time() * 1000,
                    'message' => [
                        'mid' => 'mid.IN.ADS',
                        'text' => 'From Messenger ad',
                        'referral' => [
                            'source' => 'ADS',
                            'type' => 'OPEN_THREAD',
                            'ad_id' => 'msg-ad-1',
                            'ads_context_data' => ['ad_title' => 'Messenger sale'],
                        ],
                    ],
                ]],
            ]],
        ]);

        $messengerAttribution = ConversationAttribution::query()
            ->where('business_id', $messengerBusiness->id)
            ->first();
        $this->assertSame('msg-ad-1', $messengerAttribution?->ad_id);
        $this->assertSame('Messenger sale', $messengerAttribution?->headline);

        [, $igBusiness] = $this->memberWithBusiness('IG Ads', 'ig-ads');
        $instagram = $this->connectPage($igBusiness, PlatformIdentifier::Instagram, 'ig-ads-1', 'page-ig-ads');
        $this->mockAi('Instagram reply');
        Http::fake([
            'graph.facebook.com/*/page-ig-ads/messages' => Http::response([
                'recipient_id' => 'igid-ads',
                'message_id' => 'mid.OUT.IGADS',
            ], 200),
        ]);

        $this->process($instagram, [
            'object' => 'instagram',
            'entry' => [[
                'id' => 'ig-ads-1',
                'messaging' => [[
                    'sender' => ['id' => 'igid-ads'],
                    'recipient' => ['id' => 'ig-ads-1'],
                    'referral' => [
                        'source' => 'ADS',
                        'type' => 'OPEN_THREAD',
                        'ad_id' => 'ig-ad-1',
                        'ads_context_data' => ['ad_title' => 'IG sale'],
                    ],
                ]],
            ]],
        ]);

        $igAttribution = ConversationAttribution::query()->where('business_id', $igBusiness->id)->first();
        $this->assertSame('ig-ad-1', $igAttribution?->ad_id);
        $this->assertSame(PlatformIdentifier::Instagram->value, $igAttribution?->platform);
    }

    public function test_leadgen_is_stored_for_the_owning_tenant_and_linked_by_phone(): void
    {
        [$user, $business] = $this->memberWithBusiness('Lead Shop', 'lead-shop');
        $connection = $this->connectPage($business, PlatformIdentifier::FacebookMessenger, 'page-leads');
        $whatsapp = $this->connectWhatsApp($business, 'phone-leads');

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/lead-9001')) {
                return Http::response([
                    'id' => 'lead-9001',
                    'ad_id' => 'ad-lead-1',
                    'form_id' => 'form-1',
                    'field_data' => [
                        ['name' => 'full_name', 'values' => ['Nimal Perera']],
                        ['name' => 'phone_number', 'values' => ['0771110099']],
                        ['name' => 'email', 'values' => ['nimal@example.test']],
                    ],
                ], 200);
            }

            return Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.OUT.'.uniqid()]],
            ], 200);
        });
        $this->mockAi('Thanks for messaging.');

        $this->process($connection, $this->leadgenPayload('page-leads', 'lead-9001', 'form-1', 'ad-lead-1'));

        $lead = MetaPageLead::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($lead);
        $this->assertSame('lead-9001', $lead->leadgen_id);
        $this->assertSame('retrieved', $lead->retrieval_status);
        $this->assertSame('0771110099', $lead->phone);

        $this->process($whatsapp, $this->whatsappTextPayload('phone-leads', '94771110099', 'wamid.IN.LEAD', 'Hi'));

        $conversation = Conversation::query()
            ->where('business_id', $business->id)
            ->where('channel', PlatformIdentifier::WhatsappBusiness->value)
            ->first();
        $this->assertNotNull($conversation);
        $attribution = ConversationAttribution::query()->where('conversation_id', $conversation->id)->first();
        $this->assertSame('lead-9001', $attribution?->leadgen_id);

        $order = $this->createDraftOrder($business, $user, $conversation, 'LEAD-ATTR');
        $link = OrderAttribution::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($link);
        $this->assertSame('lead-9001', $link->conversationAttribution?->leadgen_id);
    }

    public function test_tenant_a_cannot_store_or_link_tenant_b_referral_or_lead(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'attr-a');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'attr-b');
        $whatsappA = $this->connectWhatsApp($businessA, 'phone-a');
        $whatsappB = $this->connectWhatsApp($businessB, 'phone-b');
        $pageA = $this->connectPage($businessA, PlatformIdentifier::FacebookMessenger, 'page-a');
        $this->connectPage($businessB, PlatformIdentifier::FacebookMessenger, 'page-b');

        $this->mockAi('Reply');
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/lead-a')) {
                return Http::response([
                    'id' => 'lead-a',
                    'field_data' => [
                        ['name' => 'phone_number', 'values' => ['94770000001']],
                    ],
                ], 200);
            }

            return Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.OUT.'.uniqid()]],
                'recipient_id' => 'psid',
                'message_id' => 'mid.OUT.'.uniqid(),
            ], 200);
        });

        $this->process($whatsappA, $this->whatsappReferralPayload(
            'phone-a',
            '94770000001',
            'wamid.IN.A',
            'A ad',
            'clid-a',
            'ad-a',
        ));
        $this->process($whatsappB, $this->whatsappTextPayload('phone-b', '94770000001', 'wamid.IN.B', 'B chat'));
        $this->process($pageA, $this->leadgenPayload('page-a', 'lead-a', 'form-a', 'ad-a'));

        $this->assertSame(1, ConversationAttribution::query()->where('business_id', $businessA->id)->whereNotNull('ctwa_clid')->count());
        $this->assertSame(0, ConversationAttribution::query()->where('business_id', $businessB->id)->whereNotNull('ctwa_clid')->count());
        $this->assertSame(1, MetaPageLead::query()->where('business_id', $businessA->id)->count());
        $this->assertSame(0, MetaPageLead::query()->where('business_id', $businessB->id)->count());

        $conversationB = Conversation::query()->where('business_id', $businessB->id)->first();
        $this->assertNotNull($conversationB);
        $this->assertNull(
            ConversationAttribution::query()->where('conversation_id', $conversationB->id)->value('leadgen_id')
        );

        $orderB = $this->createDraftOrder($businessB, $userB, $conversationB, 'B-ATTR');
        $this->assertNull(OrderAttribution::query()->where('order_id', $orderB->id)->first());

        $conversationA = Conversation::query()->where('business_id', $businessA->id)->where('channel', PlatformIdentifier::WhatsappBusiness->value)->first();
        $orderA = $this->createDraftOrder($businessA, $userA, $conversationA, 'A-ATTR');
        $this->assertNotNull(OrderAttribution::query()->where('order_id', $orderA->id)->first());
        $this->assertSame(
            0,
            OrderAttribution::query()->where('business_id', $businessB->id)->count()
        );
    }

    public function test_instagram_only_page_can_store_leadgen_for_that_business(): void
    {
        [, $business] = $this->memberWithBusiness('IG Lead', 'ig-lead');
        $instagram = $this->connectPage($business, PlatformIdentifier::Instagram, 'ig-lead-1', 'page-ig-lead');

        Http::fake([
            'graph.facebook.com/*/lead-ig*' => Http::response([
                'id' => 'lead-ig',
                'field_data' => [
                    ['name' => 'email', 'values' => ['ig@example.test']],
                ],
            ], 200),
        ]);

        $event = PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::FacebookMessenger,
            'platform_connection_id' => null,
            'business_id' => null,
            'dedupe_key' => 'facebook_messenger:page-ig-lead:leadgen:lead-ig',
            'status' => 'accepted',
            'payload' => $this->leadgenPayload('page-ig-lead', 'lead-ig', 'form-ig', 'ad-ig'),
            'received_at' => now(),
        ]);
        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);

        $lead = MetaPageLead::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($lead);
        $this->assertSame('lead-ig', $lead->leadgen_id);
        $this->assertSame($instagram->business_id, $lead->business_id);
        $this->assertSame('processed', $event->fresh()->status);
    }

    private function fakeWhatsAppSend(string $phoneNumberId): void
    {
        Http::fake([
            'graph.facebook.com/*/'.$phoneNumberId.'/messages' => Http::sequence()
                ->push(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT.1']]], 200)
                ->push(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT.2']]], 200)
                ->push(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT.3']]], 200),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function process($connection, array $payload): void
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
     * @return array<string, mixed>
     */
    private function whatsappReferralPayload(
        string $phoneNumberId,
        string $from,
        string $wamid,
        string $text,
        string $clid,
        string $adId,
    ): array {
        $payload = $this->whatsappTextPayload($phoneNumberId, $from, $wamid, $text);
        $payload['entry'][0]['changes'][0]['value']['messages'][0]['referral'] = [
            'source_url' => 'https://fb.me/ad',
            'source_id' => $adId,
            'source_type' => 'ad',
            'headline' => 'Sale',
            'body' => 'Buy now',
            'media_type' => 'image',
            'ctwa_clid' => $clid,
        ];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function whatsappTextPayload(string $phoneNumberId, string $from, string $wamid, string $text): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'waba-attr',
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
                            'wa_id' => $from,
                        ]],
                        'messages' => [[
                            'from' => $from,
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
     * @return array<string, mixed>
     */
    private function leadgenPayload(string $pageId, string $leadgenId, string $formId, string $adId): array
    {
        return [
            'object' => 'page',
            'entry' => [[
                'id' => $pageId,
                'time' => time(),
                'changes' => [[
                    'field' => 'leadgen',
                    'value' => [
                        'leadgen_id' => $leadgenId,
                        'page_id' => $pageId,
                        'form_id' => $formId,
                        'adgroup_id' => 'adgroup-1',
                        'ad_id' => $adId,
                        'created_time' => time(),
                    ],
                ]],
            ]],
        ];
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

    private function createDraftOrder(Business $business, User $user, Conversation $conversation, string $sku)
    {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => $sku.'-P',
            'name' => 'Attributed Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku.'-V',
            'name' => 'Default',
            'price' => '250.00',
            'stock_quantity' => 0,
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'idempotency_key' => $sku.'-open',
        ]);

        return app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'conversation_id' => $conversation->id,
            'customer_name' => 'Ad Customer',
            'customer_phone' => $conversation->customer_phone,
            'delivery_fee_amount' => '0.00',
            'user' => $user,
            'idempotency_key' => $sku.'-order',
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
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
}
