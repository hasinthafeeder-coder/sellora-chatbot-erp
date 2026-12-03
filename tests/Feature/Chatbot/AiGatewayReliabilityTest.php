<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationManager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * Gateway reliability + billing separation through ConversationManager.
 */
class AiGatewayReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_gateway_failure_does_not_persist_successful_assistant_message(): void
    {
        $business = $this->makeBusiness('Fail Shop', 'fail-shop');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API server error (HTTP 500).',
                outcome: AiRequestOutcome::ProviderError,
                retryable: false,
                httpStatus: 500,
                provider: 'gemini',
            ));
        $this->app->instance(AIProviderInterface::class, $provider);

        try {
            app(ConversationManager::class)->handleCustomerMessage($conversation, 'hello');
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Failed to generate assistant response', $e->getMessage());
        }

        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(0, AiUsageLedgerEntry::query()->count());
        $this->assertTrue((bool) data_get(
            Message::query()->where('role', 'customer')->first()?->metadata,
            'ai_error'
        ));
    }

    public function test_failed_ai_requests_do_not_create_billable_usage(): void
    {
        $business = $this->makeBusiness('No Bill Shop', 'no-bill-shop');
        $this->assignPlan($business);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'rate limited',
                outcome: AiRequestOutcome::RateLimited,
                retryable: false,
                provider: 'gemini',
            ));
        $this->app->instance(AIProviderInterface::class, $provider);

        try {
            app(ConversationManager::class)->handleCustomerMessage($conversation, 'hi');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
    }

    public function test_queue_retry_idempotency_prevents_duplicate_assistant_and_billing(): void
    {
        config(['ai.gateway.max_retries' => 0, 'ai.gateway.sleep_enabled' => false]);

        $business = $this->makeBusiness('Idem Shop', 'idem-shop');
        $this->assignPlan($business);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'whatsapp_business',
            'status' => 'ai_handling',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction('gemini-3.6-flash');
                }

                return new AiProviderResponse(
                    text: 'First and only reply',
                    provider: 'gemini',
                    model: 'gemini-3.6-flash',
                    usage: AiTokenUsage::providerReported([
                        'input' => 5,
                        'output' => 3,
                        'total' => 8,
                    ]),
                );
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        $inboundMeta = ['provider_message_id' => 'wamid.RETRY_SAFE_1'];

        $first = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Need a dress',
            source: 'whatsapp_webhook',
            inboundMeta: $inboundMeta,
        );

        $second = app(ConversationManager::class)->handleCustomerMessage(
            $conversation->fresh(),
            'Need a dress',
            source: 'whatsapp_webhook',
            inboundMeta: $inboundMeta,
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());

        // Explicit billing replay remains idempotent on the same assistant message.
        app(AiUsageBillingService::class)->recordSuccessfulAiReply($business, $first);
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());

        $this->assertSame('provider_reported', data_get($first->metadata, 'provider_usage.source'));
        $this->assertSame(5, data_get($first->metadata, 'provider_usage.input_tokens'));
    }

    public function test_tenant_isolation_on_assistant_metadata_and_no_credential_leak(): void
    {
        $businessA = $this->makeBusiness('Shop A', 'shop-a-iso');
        $businessB = $this->makeBusiness('Shop B', 'shop-b-iso');

        $conversationA = Conversation::query()->create([
            'business_id' => $businessA->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                return new AiProviderResponse(
                    text: 'Reply for A only',
                    provider: 'gemini',
                );
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        $assistant = app(ConversationManager::class)->handleCustomerMessage($conversationA, 'hello');

        $this->assertSame($businessA->id, (int) $conversationA->business_id);
        $this->assertSame(
            0,
            Message::query()
                ->where('conversation_id', '!=', $conversationA->id)
                ->where('role', 'assistant')
                ->count()
        );
        $this->assertSame(
            0,
            Conversation::query()
                ->where('business_id', $businessB->id)
                ->whereHas('messages', fn ($q) => $q->where('id', $assistant->id))
                ->count()
        );
        $this->assertStringNotContainsString('GEMINI_API_KEY', json_encode($assistant->metadata));
        $this->assertSame(MessageVisibility::Customer, $assistant->visibility);
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return $business;
    }

    private function assignPlan(Business $business): void
    {
        $plan = app(BillingPlanService::class)->createPlan([
            'code' => 'gw_'.$business->slug,
            'name' => 'Gateway Plan',
            'billing_unit' => 'successful_ai_reply',
            'billing_period_kind' => 'calendar_month',
            'included_units' => 100,
            'extra_unit_rate' => '1.00',
            'currency' => 'LKR',
        ]);

        app(BillingPlanService::class)->assignPlanToBusiness($business, $plan);
    }
}
