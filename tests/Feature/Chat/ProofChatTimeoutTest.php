<?php

namespace Tests\Feature\Chat;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * Regression coverage for the staff proof-chat page and timeout-safe reply path.
 */
class ProofChatTimeoutTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_proof_chat_page_loads_for_authenticated_member(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('conversations.proof'))
            ->assertOk()
            ->assertSee('salesProofChat', false);
    }

    public function test_successful_proof_chat_message_persists_assistant_reply(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                return new AiProviderResponse(
                    text: 'Yes, that size is available.',
                    provider: 'gemini',
                    model: 'gemini-3.6-flash',
                );
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'Do you have medium?',
            ])
            ->assertCreated()
            ->assertJsonPath('role', 'assistant')
            ->assertJsonPath('content', 'Yes, that size is available.');

        $this->assertSame(2, Message::query()->where('conversation_id', $conversation->id)->count());
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'Do you have medium?',
        ]);
    }

    public function test_provider_fallback_retry_then_success_does_not_duplicate_assistant(): void
    {
        config([
            'ai.gateway.max_retries' => 1,
            'ai.gateway.sleep_enabled' => false,
            'ai.gateway.total_budget_ms' => 25000,
        ]);

        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $attempts = 0;
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) use (&$attempts) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                $attempts++;
                if ($attempts === 1) {
                    throw new AiGatewayException(
                        message: 'Gemini API server error (HTTP 500).',
                        outcome: AiRequestOutcome::ProviderError,
                        retryable: true,
                        httpStatus: 500,
                        provider: 'gemini',
                    );
                }

                return new AiProviderResponse(
                    text: 'Recovered reply',
                    provider: 'gemini',
                );
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'retry please',
            ])
            ->assertCreated()
            ->assertJsonPath('content', 'Recovered reply');

        $this->assertSame(2, $attempts);
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertSame(1, Message::query()->where('role', 'customer')->count());
    }

    public function test_order_extraction_timeout_keeps_successful_assistant_reply(): void
    {
        config([
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
            'ai.gemini.extraction_timeout' => 8,
        ]);

        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $calls = 0;
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt) use (&$calls) {
                $calls++;

                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    throw new AiGatewayException(
                        message: 'Gemini API network/timeout error: timed out',
                        outcome: AiRequestOutcome::Timeout,
                        retryable: true,
                        provider: 'gemini',
                    );
                }

                return new AiProviderResponse(
                    text: 'Thanks — I can help with that order.',
                    provider: 'gemini',
                );
            });
        $this->app->instance(AIProviderInterface::class, $provider);

        Log::spy();

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'I want to order the dress',
            ])
            ->assertCreated()
            ->assertJsonPath('content', 'Thanks — I can help with that order.');

        $this->assertGreaterThanOrEqual(2, $calls);
        $this->assertSame(1, Message::query()->where('role', 'assistant')->count());
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'I want to order the dress',
        ]);
    }

    public function test_tenant_isolation_rejects_foreign_conversation_message(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');
        $foreign = $this->conversationFor($businessB);

        $this->actingAs($userA)
            ->withHeaders($this->businessHeaders($businessA))
            ->postJson("/api/chat/conversations/{$foreign->id}/messages", [
                'message' => 'cross tenant',
            ])
            ->assertForbidden();
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name = 'Proof Shop', string $slug = 'proof-shop'): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }

    private function conversationFor(Business $business): Conversation
    {
        return Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function businessHeaders(Business $business): array
    {
        return [BusinessContext::HEADER_NAME => (string) $business->id];
    }
}
