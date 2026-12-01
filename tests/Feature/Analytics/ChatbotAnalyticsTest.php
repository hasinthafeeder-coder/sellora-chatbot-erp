<?php

namespace Tests\Feature\Analytics;

use App\Domain\Analytics\Services\PlatformChatbotAnalyticsService;
use App\Domain\Analytics\Services\TenantChatbotAnalyticsService;
use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationEvent;
use App\Domain\Conversations\Models\Message;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatbotAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_tenant_member_can_view_analytics_dashboard(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.analytics'))
            ->assertOk()
            ->assertSee('Chatbot operations analytics', false)
            ->assertSee('Current state', false)
            ->assertSee('Showing period:', false)
            ->assertSee('Billing usage summary', false);
    }

    public function test_tenant_analytics_only_include_authenticated_tenant_data(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedConversationBundle($businessA, $now->subDay(), [
            'customer' => 2,
            'assistant_success' => 2,
            'human' => 1,
            'handover' => true,
            'needs_human' => true,
        ]);
        $this->seedConversationBundle($businessB, $now->subDay(), [
            'customer' => 5,
            'assistant_success' => 5,
            'human' => 3,
            'handover' => true,
            'needs_human' => true,
        ]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $businessA,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['period']['conversations_created']);
        $this->assertSame(2, $dashboard['period']['customer_inbound_messages']);
        $this->assertSame(2, $dashboard['period']['successful_ai_replies']);
        $this->assertSame(1, $dashboard['period']['human_agent_replies']);
        $this->assertSame(1, $dashboard['period']['human_handovers']);
        $this->assertSame(1, $dashboard['current']['awaiting_human']);
    }

    public function test_tenant_cannot_access_another_tenants_analytics_via_query_parameters(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $this->seedConversationBundle($businessB, CarbonImmutable::now('Asia/Colombo')->subDay(), [
            'customer' => 4,
            'assistant_success' => 4,
        ]);

        // business_id query hints are membership-checked by BusinessContext — foreign IDs are denied.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.analytics', [
                'business_id' => $businessB->id,
                'preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS,
            ]))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.analytics', [
                'preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS,
            ]))
            ->assertOk()
            ->assertSee($businessA->name, false)
            ->assertDontSee($businessB->name, false);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $businessA,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
        );

        $this->assertSame(0, $dashboard['period']['conversations_created']);
        $this->assertSame(0, $dashboard['period']['successful_ai_replies']);
    }

    public function test_user_without_membership_cannot_access_tenant_analytics(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Orphan', 'orphan');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.analytics'))
            ->assertForbidden();
    }

    public function test_period_created_conversations_are_distinct_from_current_unresolved(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::parse('2026-11-27 12:00:00', 'Asia/Colombo');

        $old = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman->value,
            'needs_human' => true,
        ]);
        $this->forceTimestamp($old, $now->subDays(40));
        $this->assertNotNull($old->id);

        $recent = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling->value,
            'needs_human' => false,
        ]);
        $this->forceTimestamp($recent, $now->subDays(2));

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['period']['conversations_created']);
        $this->assertSame(2, $dashboard['current']['awaiting_human'] + $dashboard['current']['ai_handling']);
        $this->assertSame(2, $dashboard['current']['active_conversations']);
        $this->assertSame(1, $dashboard['current']['awaiting_human']);
    }

    public function test_successful_ai_replies_exclude_internal_notes_and_human_replies(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::Assigned->value,
            'needs_human' => true,
        ]);
        $this->forceTimestamp($conversation, $now->subDay());

        $assistant = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'metadata' => ['outcome' => 'success'],
        ]);
        $this->forceTimestamp($assistant, $now->subHours(3));

        $human = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'human',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Agent reply',
        ]);
        $this->forceTimestamp($human, $now->subHours(2));

        $note = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'system',
            'visibility' => MessageVisibility::Internal,
            'content' => 'Internal note',
        ]);
        $this->forceTimestamp($note, $now->subHours(1));

        $failedAssistant = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Queued failure path',
            'metadata' => ['outcome' => 'error'],
        ]);
        $this->forceTimestamp($failedAssistant, $now->subMinutes(30));

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['period']['successful_ai_replies']);
        $this->assertSame(1, $dashboard['period']['human_agent_replies']);
        $this->assertSame(0, $dashboard['period']['customer_inbound_messages']);
    }

    public function test_duplicate_webhook_rows_do_not_inflate_failure_counts_beyond_persisted_rows(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
            'business_id' => $business->id,
            'dedupe_key' => 'unique-a',
            'status' => 'failed',
            'payload' => ['ignored' => true],
            'error_message' => 'boom',
            'received_at' => $now->subHour()->utc(),
        ]);
        PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
            'business_id' => $business->id,
            'dedupe_key' => 'unique-b',
            'status' => 'processed',
            'payload' => ['ignored' => true],
            'received_at' => $now->subHour()->utc(),
        ]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['period']['webhook_processing_failures']);
    }

    public function test_delivery_status_webhooks_are_not_counted_as_inbound_messages(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        // Status webhook events create no customer messages — only a webhook row.
        PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
            'business_id' => $business->id,
            'dedupe_key' => 'status-only',
            'status' => 'processed',
            'payload' => ['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.1']]]]]]]],
            'received_at' => $now->subHour()->utc(),
        ]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(0, $dashboard['period']['customer_inbound_messages']);
        $this->assertSame(0, $dashboard['period']['successful_ai_replies']);
    }

    public function test_human_handovers_use_handover_requested_events(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman->value,
            'needs_human' => true,
        ]);
        $this->forceTimestamp($conversation, $now->subDay());

        $handover = ConversationEvent::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'event_type' => ConversationEventType::HandoverRequested->value,
        ]);
        ConversationEvent::query()->whereKey($handover->id)->update([
            'created_at' => $now->subHours(5)->utc(),
        ]);
        // Assignment/takeover events must not inflate handover counts.
        $assigned = ConversationEvent::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'event_type' => ConversationEventType::AgentAssigned->value,
        ]);
        ConversationEvent::query()->whereKey($assigned->id)->update([
            'created_at' => $now->subHours(4)->utc(),
        ]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['period']['human_handovers']);
    }

    public function test_paused_disconnected_and_unconfigured_states_display_correctly(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        ChatbotSetting::query()->create([
            'business_id' => $business->id,
            'status' => ChatbotStatus::Paused,
        ]);

        PlatformConnection::query()->create([
            'business_id' => $business->id,
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'wa-1',
            'display_name' => 'WA',
            'status' => PlatformConnectionStatus::Disconnected,
            'webhook_subscribed' => false,
            'outbound_enabled' => false,
            'disconnected_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.analytics'))
            ->assertOk()
            ->assertSee('Paused', false)
            ->assertSee('Disconnected', false)
            ->assertSee('Setup not configured', false);
    }

    public function test_empty_datasets_render_without_fabricated_counts(): void
    {
        [$user, $business] = $this->memberWithBusiness('Empty Shop', 'empty-shop');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.analytics'))
            ->assertOk()
            ->assertSee('0', false)
            ->assertSee('No accounts connected', false)
            ->assertSee('No webhook failures in this period', false)
            ->assertSee('No billing plan assigned', false);
    }

    public function test_custom_date_range_validation_rejects_oversized_ranges(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('chatbot.analytics'))
            ->get(route('chatbot.analytics', [
                'preset' => 'custom',
                'from' => '2026-01-01',
                'to' => '2026-06-01',
            ]))
            ->assertRedirect(route('chatbot.analytics'))
            ->assertSessionHasErrors(['from']);
    }

    public function test_timezone_boundaries_use_business_timezone(): void
    {
        [, $business] = $this->memberWithBusiness('Colombo Shop', 'colombo-shop');
        $business->forceFill(['timezone' => 'Asia/Colombo'])->save();

        // 2026-11-26 23:30 Colombo = still "yesterday" locally.
        $localEveningBefore = CarbonImmutable::parse('2026-11-26 23:30:00', 'Asia/Colombo');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling->value,
            'needs_human' => false,
        ]);
        $this->forceTimestamp($conversation, $localEveningBefore);

        $now = CarbonImmutable::parse('2026-11-27 10:00:00', 'Asia/Colombo');
        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_TODAY],
            $now,
        );

        $this->assertSame(0, $dashboard['period']['conversations_created']);

        $week = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );
        $this->assertSame(1, $week['period']['conversations_created']);
    }

    public function test_super_admin_analytics_aggregates_multiple_tenants(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $now = CarbonImmutable::now(PlatformChatbotAnalyticsService::PLATFORM_TIMEZONE);

        ChatbotSetting::query()->create(['business_id' => $businessA->id, 'status' => ChatbotStatus::Active]);
        ChatbotSetting::query()->create(['business_id' => $businessB->id, 'status' => ChatbotStatus::Paused]);

        $this->seedConversationBundle($businessA, $now->subDay(), [
            'customer' => 1,
            'assistant_success' => 1,
            'handover' => true,
        ]);
        $this->seedConversationBundle($businessB, $now->subDay(), [
            'customer' => 2,
            'assistant_success' => 2,
            'handover' => true,
        ]);

        $dashboard = app(PlatformChatbotAnalyticsService::class)->dashboard(
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            20,
            $now,
        );

        $this->assertSame(2, $dashboard['totals']['total_businesses']);
        $this->assertSame(1, $dashboard['totals']['chatbots_active']);
        $this->assertSame(1, $dashboard['totals']['chatbots_paused']);
        $this->assertSame(0, $dashboard['totals']['chatbots_unconfigured']);
        $this->assertSame(2, $dashboard['totals']['conversations_created']);
        $this->assertSame(3, $dashboard['totals']['successful_ai_replies']);
        $this->assertSame(2, $dashboard['totals']['human_handovers']);

        $this->actingAs($admin)
            ->get(route('admin.analytics.index'))
            ->assertOk()
            ->assertSee('Chatbot platform analytics', false)
            ->assertSee('Shop A', false)
            ->assertSee('Shop B', false)
            ->assertDontSee('customer_phone', false);
    }

    public function test_non_admin_cannot_access_platform_analytics(): void
    {
        [$user] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->get(route('admin.analytics.index'))
            ->assertForbidden();
    }

    public function test_billing_summary_remains_separate_from_analytics_range(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            [
                'preset' => AnalyticsDateRange::PRESET_CUSTOM,
                'from' => $now->subDays(3)->toDateString(),
                'to' => $now->toDateString(),
            ],
            $now,
        );

        $this->assertSame(AnalyticsDateRange::PRESET_CUSTOM, $dashboard['range']['preset']);
        $this->assertArrayHasKey('configured', $dashboard['billing']);
        $this->assertFalse($dashboard['billing']['configured']);
        $this->assertStringContainsString('pending', strtolower($dashboard['metric_notes']['billing']));
    }

    public function test_pagination_and_date_filters_work_together_for_platform_table(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $now = CarbonImmutable::now(PlatformChatbotAnalyticsService::PLATFORM_TIMEZONE);

        for ($i = 1; $i <= 3; $i++) {
            $this->makeBusiness("Biz {$i}", "biz-{$i}");
        }

        $this->actingAs($admin)
            ->get(route('admin.analytics.index', [
                'preset' => AnalyticsDateRange::PRESET_LAST_30_DAYS,
                'per_page' => 2,
            ]))
            ->assertOk()
            ->assertSee('Biz 1', false)
            ->assertSee('Biz 2', false);

        $dashboard = app(PlatformChatbotAnalyticsService::class)->dashboard(
            ['preset' => AnalyticsDateRange::PRESET_LAST_30_DAYS],
            2,
            $now,
        );

        $this->assertSame(2, $dashboard['tenants']->perPage());
        $this->assertSame(3, $dashboard['tenants']->total());
    }

    /**
     * @param  array{
     *     customer?: int,
     *     assistant_success?: int,
     *     human?: int,
     *     handover?: bool,
     *     needs_human?: bool
     * }  $opts
     */
    private function seedConversationBundle(Business $business, CarbonImmutable $at, array $opts): Conversation
    {
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ! empty($opts['needs_human'])
                ? ConversationStatus::NeedsHuman->value
                : ConversationStatus::AiHandling->value,
            'needs_human' => ! empty($opts['needs_human']),
        ]);
        $this->forceTimestamp($conversation, $at);

        for ($i = 0; $i < (int) ($opts['customer'] ?? 0); $i++) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'role' => 'customer',
                'visibility' => MessageVisibility::Customer,
                'content' => "Customer {$i}",
            ]);
            $this->forceTimestamp($message, $at);
        }

        for ($i = 0; $i < (int) ($opts['assistant_success'] ?? 0); $i++) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'role' => 'assistant',
                'visibility' => MessageVisibility::Customer,
                'content' => "Assistant {$i}",
                'metadata' => ['outcome' => 'success', 'provider' => 'test'],
            ]);
            $this->forceTimestamp($message, $at);
        }

        for ($i = 0; $i < (int) ($opts['human'] ?? 0); $i++) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'role' => 'human',
                'visibility' => MessageVisibility::Customer,
                'content' => "Human {$i}",
            ]);
            $this->forceTimestamp($message, $at);
        }

        if (! empty($opts['handover'])) {
            $event = ConversationEvent::query()->create([
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'event_type' => ConversationEventType::HandoverRequested->value,
            ]);
            ConversationEvent::query()->whereKey($event->id)->update([
                'created_at' => $at->utc(),
            ]);
        }

        return $conversation;
    }

    private function forceTimestamp(\Illuminate\Database\Eloquent\Model $model, CarbonImmutable $at): void
    {
        $model->newQuery()->whereKey($model->getKey())->update([
            'created_at' => $at->utc(),
            'updated_at' => $at->utc(),
        ]);
        $model->refresh();
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness($name, $slug);
        $this->attach($user, $business);

        return [$user, $business];
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
    }

    private function attach(User $user, Business $business): BusinessMembership
    {
        return app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
