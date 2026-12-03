<?php

namespace Tests\Feature\Billing;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\AiUsageEligibilityService;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class AiUsageEligibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_enforcement_blocks_ai_when_no_plan_assigned(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);

        $business = app(BusinessService::class)->create([
            'name' => 'Eligibility Shop',
            'slug' => 'eligibility-shop',
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'customer_name' => 'Customer',
        ]);

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Hello, do you have dresses?',
            'chat_api',
        );

        $this->assertSame('system', $reply->role);
        $this->assertTrue((bool) data_get($reply->metadata, 'ai_eligibility_blocked'));
        $this->assertSame('no_active_plan', data_get($reply->metadata, 'ai_eligibility_code'));
        $this->assertTrue(
            SecurityAuditEvent::query()
                ->where('event_type', 'ai.eligibility_blocked')
                ->where('business_id', $business->id)
                ->exists()
        );
    }

    public function test_hard_capped_plan_blocks_when_enforcement_enabled(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);

        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Hard Cap Shop',
            'slug' => 'hard-cap-shop',
        ]);

        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'name' => 'Hard Cap',
            'code' => 'hard_cap',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 0,
            'extra_unit_rate' => '0.00',
            'currency' => 'LKR',
            'is_active' => true,
        ]);
        $plans->assignPlanToBusiness($business, $plan, $admin);

        $eligibility = app(AiUsageEligibilityService::class)->evaluate($business);

        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('hard_capped', $eligibility['code']);
        $this->assertTrue($eligibility['hard_capped']);
        $this->assertFalse($eligibility['allows_extra_usage']);
    }

    public function test_enforcement_off_allows_ai_without_plan(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => false]);

        $business = app(BusinessService::class)->create([
            'name' => 'Dev Shop',
            'slug' => 'dev-shop',
        ]);

        $eligibility = app(AiUsageEligibilityService::class)->evaluate($business);

        $this->assertTrue($eligibility['eligible']);
        $this->assertSame('no_active_plan', $eligibility['code']);
        $this->assertFalse($eligibility['would_block']);
    }

    public function test_enforcement_off_conversation_manager_allows_generation_without_plan(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => false]);

        $business = app(BusinessService::class)->create([
            'name' => 'Dev Allow Shop',
            'slug' => 'dev-allow-shop',
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'customer_name' => 'Customer',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt) {
            if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                return AiProviderTestResponses::notReadyExtraction();
            }

            return AiProviderTestResponses::salesText('Hello from eligible-dev path.');
        });
        $provider->shouldReceive('generate')->andReturn('Hello from eligible-dev path.');
        $this->app->instance(AIProviderInterface::class, $provider);

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Hello there',
            'chat_api',
        );

        $this->assertSame('assistant', $reply->role);
        $this->assertFalse((bool) data_get($reply->metadata, 'ai_eligibility_blocked'));
    }

    public function test_recording_refuses_hard_capped_overage_under_lock(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);

        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Cap Record Shop',
            'slug' => 'cap-record-shop',
        ]);

        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'name' => 'One Unit Cap',
            'code' => 'one_unit_cap',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 1,
            'extra_unit_rate' => '0.00',
            'currency' => 'LKR',
            'is_active' => true,
        ]);
        $plans->assignPlanToBusiness($business, $plan, $admin);

        $billing = app(AiUsageBillingService::class);

        $first = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'cap-first',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'test',
            quantity: 1,
            usageAt: now(),
        );
        $this->assertSame(UsageProcessingOutcome::Recorded, $first->processing_outcome);

        $second = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'cap-second',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'test',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame(UsageProcessingOutcome::SkippedIneligible, $second->processing_outcome);
        $this->assertSame(
            'hard_capped_allowance_exhausted',
            data_get($second->diagnostic_metadata, 'skip_reason')
        );
        $this->assertSame(
            1,
            AiUsageLedgerEntry::query()
                ->where('business_id', $business->id)
                ->where('processing_outcome', UsageProcessingOutcome::Recorded->value)
                ->count()
        );

        $eligibility = app(AiUsageEligibilityService::class)->evaluate($business);
        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('hard_capped', $eligibility['code']);
    }

    public function test_guarded_generation_blocks_second_turn_after_finite_allowance_exhausted(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);

        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Guard Shop',
            'slug' => 'guard-shop',
        ]);

        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'name' => 'Guard Cap',
            'code' => 'guard_cap',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 1,
            'extra_unit_rate' => '0.00',
            'currency' => 'LKR',
            'is_active' => true,
        ]);
        $plans->assignPlanToBusiness($business, $plan, $admin);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt) {
            if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                return AiProviderTestResponses::notReadyExtraction();
            }

            return AiProviderTestResponses::salesText('First allowance reply.');
        });
        $provider->shouldReceive('generate')->andReturn('First allowance reply.');
        $this->app->instance(AIProviderInterface::class, $provider);

        $firstConversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'customer_name' => 'A',
        ]);

        $first = app(ConversationManager::class)->handleCustomerMessage(
            $firstConversation,
            'First message',
            'chat_api',
        );
        $this->assertSame('assistant', $first->role);

        $secondConversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'customer_name' => 'B',
        ]);

        $second = app(ConversationManager::class)->handleCustomerMessage(
            $secondConversation,
            'Second message',
            'chat_api',
        );

        $this->assertSame('system', $second->role);
        $this->assertTrue((bool) data_get($second->metadata, 'ai_eligibility_blocked'));
        $this->assertSame('hard_capped', data_get($second->metadata, 'ai_eligibility_code'));
    }

    public function test_generation_lock_timeout_fails_closed_under_enforcement(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);

        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Lock Timeout Shop',
            'slug' => 'lock-timeout-shop',
        ]);

        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'name' => 'Lock Timeout Cap',
            'code' => 'lock_timeout_cap',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 5,
            'extra_unit_rate' => '0.00',
            'currency' => 'LKR',
            'is_active' => true,
        ]);
        $plans->assignPlanToBusiness($business, $plan, $admin);

        $lock = Mockery::mock();
        $lock->shouldReceive('block')
            ->once()
            ->andThrow(new LockTimeoutException('simulated lock wait timeout'));

        Cache::shouldReceive('lock')
            ->once()
            ->andReturn($lock);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->never();
        $this->app->instance(AIProviderInterface::class, $provider);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'customer_name' => 'Customer',
        ]);

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Hello during lock contention',
            'chat_api',
        );

        $this->assertSame('system', $reply->role);
        $this->assertTrue((bool) data_get($reply->metadata, 'ai_eligibility_blocked'));
        $this->assertSame('eligibility_lock_timeout', data_get($reply->metadata, 'ai_eligibility_code'));
        $this->assertTrue(
            SecurityAuditEvent::query()
                ->where('event_type', 'ai.eligibility_blocked')
                ->where('business_id', $business->id)
                ->exists()
        );
        $this->assertSame(
            0,
            AiUsageLedgerEntry::query()->where('business_id', $business->id)->count()
        );
    }

    public function test_generation_lock_unavailable_fails_closed_under_enforcement(): void
    {
        config(['sellora.billing.ai_eligibility_enforcement' => true]);

        $admin = User::factory()->platformAdmin()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Lock Unavailable Shop',
            'slug' => 'lock-unavailable-shop',
        ]);

        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'name' => 'Lock Unavailable Cap',
            'code' => 'lock_unavailable_cap',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 3,
            'extra_unit_rate' => '0.00',
            'currency' => 'LKR',
            'is_active' => true,
        ]);
        $plans->assignPlanToBusiness($business, $plan, $admin);

        Cache::shouldReceive('lock')
            ->once()
            ->andThrow(new RuntimeException('This cache store does not support atomic locks.'));

        $result = app(AiUsageEligibilityService::class)->withGenerationEligibility(
            $business,
            fn (array $eligibility) => $eligibility,
        );

        $this->assertFalse($result['eligible']);
        $this->assertTrue($result['would_block']);
        $this->assertSame('eligibility_lock_unavailable', $result['code']);
    }
}
