<?php

namespace Tests\Feature\Analytics;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Enums\AiTokenUsageSource;
use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\Analytics\Services\PlatformChatbotAnalyticsService;
use App\Domain\Analytics\Services\TenantChatbotAnalyticsService;
use App\Domain\Analytics\Support\AnalyticsDateRange;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiGatewayReliabilityAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_tenant_analytics_show_correct_ai_success_and_failure_aggregates(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::parse('2026-11-27 12:00:00', 'Asia/Colombo');

        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHours(2), attemptCount: 1, tokens: [10, 5, 15]);
        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHours(1), attemptCount: 2, tokens: [4, 2, 6]);
        $this->seedEvent($business->id, AiRequestOutcome::Timeout, $now->subHours(3), attemptCount: 3);
        $this->seedEvent($business->id, AiRequestOutcome::RateLimited, $now->subHours(4), attemptCount: 1);
        $this->seedEvent($business->id, AiRequestOutcome::ProviderError, $now->subHours(5), attemptCount: 1);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $ai = $dashboard['ai_reliability'];
        $this->assertSame(5, $ai['attempts']);
        $this->assertSame(2, $ai['successful_requests']);
        $this->assertSame(3, $ai['failed_requests']);
        $this->assertSame(1, $ai['timeout_count']);
        $this->assertSame(1, $ai['rate_limited_count']);
        $this->assertSame(40.0, $ai['success_rate_percent']);
        $this->assertSame('ai_request_attempts', $ai['success_rate_denominator']);
        $this->assertSame(1, $ai['failures_by_category']['timeout']);
        $this->assertSame(1, $ai['failures_by_category']['rate_limited']);
        $this->assertSame(1, $ai['failures_by_category']['provider_error']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.analytics', ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS]))
            ->assertOk()
            ->assertSee('AI gateway reliability', false)
            ->assertSee('Failures by category', false);
    }

    public function test_failure_categories_and_retry_counts_use_consistent_definitions(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        // attempt_count=3 → 2 retry extra attempts; attempt_count=1 → 0.
        $this->seedEvent($business->id, AiRequestOutcome::Timeout, $now->subHour(), attemptCount: 3);
        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 1);

        $ai = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        )['ai_reliability'];

        $this->assertSame(2, $ai['retry_extra_attempts']);
        $this->assertSame(1, $ai['requests_with_retries']);
        $this->assertSame(1, $ai['failures_by_category']['timeout']);
        $this->assertSame(0, $ai['failures_by_category']['authentication']);
    }

    public function test_missing_provider_token_usage_is_unavailable_not_fabricated_zero(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 1, tokens: null);
        $this->seedEvent($business->id, AiRequestOutcome::Timeout, $now->subHour(), attemptCount: 2, tokens: null);

        $tokens = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        )['ai_reliability']['provider_token_usage'];

        $this->assertSame(0, $tokens['requests_with_provider_reported_usage']);
        $this->assertSame(2, $tokens['requests_with_unavailable_usage']);
        $this->assertNull($tokens['input_tokens']);
        $this->assertNull($tokens['output_tokens']);
        $this->assertNull($tokens['total_tokens']);
        $this->assertTrue($tokens['not_billable']);
    }

    public function test_provider_reported_tokens_are_summed_and_kept_separate_from_billing(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 1, tokens: [11, 9, 20]);
        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 1, tokens: [1, 1, 2]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $tokens = $dashboard['ai_reliability']['provider_token_usage'];
        $this->assertSame(12, $tokens['input_tokens']);
        $this->assertSame(10, $tokens['output_tokens']);
        $this->assertSame(22, $tokens['total_tokens']);
        $this->assertStringContainsString('not the tenant successful_ai_reply', strtolower($tokens['billing_note']));
        $this->assertArrayHasKey('configured', $dashboard['billing']);
    }

    public function test_date_filters_apply_to_ai_reliability_metrics(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::parse('2026-11-27 15:00:00', 'Asia/Colombo');

        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subDays(2), attemptCount: 1);
        $this->seedEvent($business->id, AiRequestOutcome::Timeout, $now->subDays(20), attemptCount: 1);

        $today = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_TODAY],
            $now,
        )['ai_reliability'];
        $this->assertSame(0, $today['attempts']);
        $this->assertNull($today['success_rate_percent']);

        $week = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        )['ai_reliability'];
        $this->assertSame(1, $week['attempts']);
        $this->assertSame(1, $week['successful_requests']);

        $month = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_30_DAYS],
            $now,
        )['ai_reliability'];
        $this->assertSame(2, $month['attempts']);
        $this->assertSame(1, $month['failed_requests']);
    }

    public function test_tenant_a_cannot_access_tenant_b_ai_reliability(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedEvent($businessB->id, AiRequestOutcome::Timeout, $now->subHour(), attemptCount: 4, tokens: [99, 99, 198]);
        $this->seedEvent($businessB->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 1, tokens: [50, 50, 100]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $businessA,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(0, $dashboard['ai_reliability']['attempts']);
        $this->assertSame(0, $dashboard['ai_reliability']['failed_requests']);
        $this->assertNull($dashboard['ai_reliability']['provider_token_usage']['total_tokens']);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.analytics', ['business_id' => $businessB->id]))
            ->assertForbidden();
    }

    public function test_super_admin_aggregates_and_pagination_remain_tenant_safe(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        [, $businessA] = $this->memberWithBusiness('Alpha Shop', 'alpha-shop');
        [, $businessB] = $this->memberWithBusiness('Beta Shop', 'beta-shop');
        $now = CarbonImmutable::now(PlatformChatbotAnalyticsService::PLATFORM_TIMEZONE);

        $this->seedEvent($businessA->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 2, tokens: [3, 1, 4]);
        $this->seedEvent($businessA->id, AiRequestOutcome::Timeout, $now->subHour(), attemptCount: 1);
        $this->seedEvent($businessB->id, AiRequestOutcome::RateLimited, $now->subHour(), attemptCount: 3);

        $dashboard = app(PlatformChatbotAnalyticsService::class)->dashboard(
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            1,
            $now,
        );

        $this->assertSame(3, $dashboard['ai_reliability']['attempts']);
        $this->assertSame(1, $dashboard['ai_reliability']['successful_requests']);
        $this->assertSame(2, $dashboard['ai_reliability']['failed_requests']);
        $this->assertSame(3, $dashboard['ai_reliability']['retry_extra_attempts']); // (2-1) + (3-1)
        $this->assertSame(1, $dashboard['tenants']->perPage());
        $this->assertSame(2, $dashboard['tenants']->total());

        $rows = collect($dashboard['tenants']->items())->keyBy('slug');
        $this->assertSame(2, $rows['alpha-shop']['ai_attempts']);
        $this->assertSame(1, $rows['alpha-shop']['ai_failed_requests']);
        $this->assertSame(4, $rows['alpha-shop']['provider_reported_total_tokens']);

        $this->actingAs($admin)
            ->get(route('admin.analytics.index', ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS, 'per_page' => 1]))
            ->assertOk()
            ->assertSee('AI gateway reliability', false)
            ->assertDontSee('AIza', false)
            ->assertDontSee('system_prompt', false);
    }

    public function test_outbound_whatsapp_failures_are_not_counted_as_ai_generation_failures(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedEvent($business->id, AiRequestOutcome::Success, $now->subHour(), attemptCount: 1, tokens: [2, 2, 4]);

        PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
            'business_id' => $business->id,
            'dedupe_key' => 'outbound-fail-'.uniqid(),
            'status' => 'failed',
            'payload' => ['statuses' => [['status' => 'failed']]],
            'error_message' => 'outbound delivery failed',
            'received_at' => $now->subHour()->utc(),
        ]);

        // Customer-visible assistant success already persisted — outbound failure is separate.
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'whatsapp',
            'status' => ConversationStatus::AiHandling->value,
            'needs_human' => false,
        ]);
        Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Delivered later maybe',
            'metadata' => [
                'outcome' => 'success',
                'delivery_status' => 'failed',
            ],
        ]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(1, $dashboard['ai_reliability']['attempts']);
        $this->assertSame(1, $dashboard['ai_reliability']['successful_requests']);
        $this->assertSame(0, $dashboard['ai_reliability']['failed_requests']);
        $this->assertSame(1, $dashboard['period']['webhook_processing_failures']);
        $this->assertSame(1, $dashboard['period']['successful_ai_replies']);
    }

    public function test_ai_failures_do_not_create_billable_successful_reply_entries(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');

        $this->seedEvent($business->id, AiRequestOutcome::Authentication, $now->subHour(), attemptCount: 1);
        $this->seedEvent($business->id, AiRequestOutcome::Timeout, $now->subHour(), attemptCount: 3);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman->value,
            'needs_human' => true,
        ]);
        Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'hello',
            'metadata' => [
                'ai_error' => true,
                'ai_outcome' => AiRequestOutcome::Timeout->value,
            ],
        ]);

        $dashboard = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        );

        $this->assertSame(2, $dashboard['ai_reliability']['failed_requests']);
        $this->assertSame(0, $dashboard['ai_reliability']['successful_requests']);
        $this->assertSame(0, $dashboard['period']['successful_ai_replies']);
        $this->assertSame(0, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
    }

    public function test_empty_period_success_rate_is_null_not_zero_percent(): void
    {
        [, $business] = $this->memberWithBusiness('Empty', 'empty-rel');
        $now = CarbonImmutable::now('Asia/Colombo');

        $ai = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_TODAY],
            $now,
        )['ai_reliability'];

        $this->assertSame(0, $ai['attempts']);
        $this->assertNull($ai['success_rate_percent']);
        $this->assertNull($ai['provider_token_usage']['total_tokens']);
    }

    public function test_recovery_outcomes_from_message_metadata(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $now = CarbonImmutable::now('Asia/Colombo');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'whatsapp',
            'status' => ConversationStatus::AiHandling->value,
            'needs_human' => false,
        ]);

        $recovered = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'recovered',
            'metadata' => [
                'ai_recovered' => true,
                'ai_recovery_attempts' => 2,
                'ai_error' => false,
            ],
        ]);
        Message::query()->whereKey($recovered->id)->update([
            'created_at' => $now->subHour()->utc(),
            'updated_at' => $now->subHour()->utc(),
        ]);
        $failed = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => 'still failing',
            'metadata' => [
                'ai_error' => true,
                'ai_recovery_attempts' => 3,
            ],
        ]);
        Message::query()->whereKey($failed->id)->update([
            'created_at' => $now->subHour()->utc(),
            'updated_at' => $now->subHour()->utc(),
        ]);

        $recovery = app(TenantChatbotAnalyticsService::class)->dashboardForBusiness(
            $business,
            ['preset' => AnalyticsDateRange::PRESET_LAST_7_DAYS],
            $now,
        )['ai_reliability']['recovery'];

        $this->assertSame(1, $recovery['recovered_turns']);
        $this->assertSame(1, $recovery['still_failed_ai_error']);
        $this->assertSame(5, $recovery['recovery_attempt_increments']);
    }

    public function test_non_admin_cannot_access_platform_ai_reliability(): void
    {
        [$user] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->get(route('admin.analytics.index'))
            ->assertForbidden();
    }

    /**
     * @param  array{0: int, 1: int, 2: int}|null  $tokens
     */
    private function seedEvent(
        int $businessId,
        AiRequestOutcome $outcome,
        CarbonImmutable $at,
        int $attemptCount = 1,
        ?array $tokens = null,
    ): AiRequestEvent {
        $event = AiRequestEvent::query()->create([
            'business_id' => $businessId,
            'conversation_id' => null,
            'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'outcome' => $outcome->value,
            'provider' => 'gemini',
            'model' => 'gemini-test',
            'attempt_count' => $attemptCount,
            'duration_ms' => 100,
            'retryable' => $outcome !== AiRequestOutcome::Success,
            'http_status' => null,
            'token_usage_source' => $tokens === null
                ? AiTokenUsageSource::Unavailable->value
                : AiTokenUsageSource::ProviderReported->value,
            'input_tokens' => $tokens[0] ?? null,
            'output_tokens' => $tokens[1] ?? null,
            'total_tokens' => $tokens[2] ?? null,
            'created_at' => $at->utc(),
        ]);

        return $event;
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

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
