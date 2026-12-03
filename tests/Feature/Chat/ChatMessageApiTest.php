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
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Database\Seeders\TestProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class ChatMessageApiTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_unauthenticated_chat_is_rejected(): void
    {
        $this->postJson('/api/chat/conversations')
            ->assertUnauthorized();
    }

    public function test_chat_message_requires_message_field(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['message']);
    }

    public function test_chat_message_rejects_empty_message(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => '   ',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['message']);
    }

    public function test_chat_message_persists_customer_and_assistant_messages(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $this->seedCatalog($business);

        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->andReturnUsing(function (string $systemPrompt, string $userMessage, array $options = []) {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                $this->assertStringContainsString("Women's Linen Dress", $systemPrompt);
                $this->assertStringContainsString('Authoritative business and product knowledge', $systemPrompt);
                $this->assertSame('black colour eka thiyenawada?', $userMessage);
                $this->assertArrayHasKey('history', $options);

                return new AiProviderResponse(
                    text: 'Ow, Black colour eka thiyenawa. Size eka mokadda?',
                    provider: 'gemini',
                );
            });
        $provider->shouldReceive('generate')->andReturn('Ow, Black colour eka thiyenawa. Size eka mokadda?');

        $this->app->instance(AIProviderInterface::class, $provider);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'black colour eka thiyenawada?',
            ]);

        $response->assertCreated()
            ->assertJsonPath('role', 'assistant')
            ->assertJsonPath('content', 'Ow, Black colour eka thiyenawa. Size eka mokadda?')
            ->assertJsonMissingPath('error');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'black colour eka thiyenawada?',
        ]);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => 'Ow, Black colour eka thiyenawa. Size eka mokadda?',
        ]);

        $this->assertSame(2, Message::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_chat_message_returns_502_without_leaking_provider_errors(): void
    {
        config([
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
        ]);

        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = [
                'level' => $event->level,
                'message' => $event->message,
                'context' => $event->context,
            ];
        });

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API request failed: 500 secret-key-xyz',
                outcome: AiRequestOutcome::ProviderError,
                retryable: true,
                httpStatus: 500,
                provider: 'gemini',
                model: 'gemini-3.6-flash',
            ));
        $provider->shouldReceive('generate')->andThrow(new \RuntimeException('Gemini API request failed: 500 secret-key-xyz'));

        $this->app->instance(AIProviderInterface::class, $provider);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello',
            ]);

        $response->assertStatus(502)
            ->assertJsonPath('message', 'The assistant could not generate a reply right now. Please try again.')
            ->assertJsonMissingPath('error');

        $this->assertStringNotContainsString('secret-key-xyz', $response->getContent());
        $this->assertStringNotContainsString('Gemini API', $response->getContent());

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'hello',
        ]);

        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
        ]);

        $customer = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('role', 'customer')
            ->first();
        $this->assertNotNull($customer);
        $this->assertSame(AiRequestOutcome::ProviderError->value, data_get($customer->metadata, 'ai_outcome'));
        $this->assertSame(500, data_get($customer->metadata, 'ai_http_status'));
        $this->assertTrue((bool) data_get($customer->metadata, 'ai_retryable'));
        $this->assertNotEmpty(data_get($customer->metadata, 'ai_request_id'));

        $generationFailed = collect($logged)->first(
            fn (array $entry): bool => ($entry['message'] ?? null) === 'chat.assistant_generation_failed'
        );
        $this->assertNotNull($generationFailed);
        $this->assertSame(AiRequestOutcome::ProviderError->value, $generationFailed['context']['outcome'] ?? null);
        $this->assertSame(500, $generationFailed['context']['http_status'] ?? null);
        $this->assertSame('gemini', $generationFailed['context']['provider'] ?? null);
        $this->assertStringNotContainsString('secret-key-xyz', json_encode($generationFailed['context']) ?: '');

        $apiUnavailable = collect($logged)->first(
            fn (array $entry): bool => ($entry['message'] ?? null) === 'chat.api.assistant_reply_unavailable'
        );
        $this->assertNotNull($apiUnavailable);
        $this->assertSame(AiRequestOutcome::ProviderError->value, $apiUnavailable['context']['outcome'] ?? null);
        $this->assertSame(500, $apiUnavailable['context']['http_status'] ?? null);
        $this->assertStringNotContainsString('secret-key-xyz', json_encode($apiUnavailable['context']) ?: '');
    }

    public function test_chat_message_returns_502_when_gemini_api_key_missing(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        config(['ai.gemini.api_key' => null]);

        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged): void {
            $logged[] = [
                'message' => $event->message,
                'context' => $event->context,
            ];
        });

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello',
            ]);

        $response->assertStatus(502)
            ->assertJsonPath('message', 'The assistant could not generate a reply right now. Please try again.')
            ->assertJsonMissingPath('error');

        $this->assertStringNotContainsString('GEMINI_API_KEY', $response->getContent());

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'hello',
        ]);

        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
        ]);

        $customer = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('role', 'customer')
            ->first();
        $this->assertSame(AiRequestOutcome::Configuration->value, data_get($customer?->metadata, 'ai_outcome'));

        $generationFailed = collect($logged)->first(
            fn (array $entry): bool => ($entry['message'] ?? null) === 'chat.assistant_generation_failed'
        );
        $this->assertNotNull($generationFailed);
        $this->assertSame(AiRequestOutcome::Configuration->value, $generationFailed['context']['outcome'] ?? null);
        $this->assertFalse((bool) ($generationFailed['context']['retryable'] ?? true));
    }

    public function test_chat_message_returns_502_on_empty_provider_response(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini Interactions API returned an empty assistant text response.',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                httpStatus: 200,
                provider: 'gemini',
            ));

        $this->app->instance(AIProviderInterface::class, $provider);

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello',
            ])
            ->assertStatus(502)
            ->assertJsonPath('message', 'The assistant could not generate a reply right now. Please try again.');

        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
        ]);
    }

    public function test_chat_message_returns_502_on_authentication_failure(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API authentication/authorization failed (HTTP 401). Check GEMINI_API_KEY.',
                outcome: AiRequestOutcome::Authentication,
                retryable: false,
                httpStatus: 401,
                provider: 'gemini',
            ));

        $this->app->instance(AIProviderInterface::class, $provider);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello',
            ]);

        $response->assertStatus(502)
            ->assertJsonPath('message', 'The assistant could not generate a reply right now. Please try again.');

        $this->assertStringNotContainsString('GEMINI_API_KEY', $response->getContent());
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
        ]);
    }

    public function test_chat_message_timeout_returns_user_friendly_502_without_leaking_internals(): void
    {
        config([
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
        ]);

        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API network/timeout error: cURL error 28: Operation timed out after 20001 milliseconds',
                outcome: AiRequestOutcome::Timeout,
                retryable: true,
                provider: 'gemini',
                model: 'gemini-3.6-flash',
            ));

        $this->app->instance(AIProviderInterface::class, $provider);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello timeout',
            ]);

        $response->assertStatus(502)
            ->assertJsonPath(
                'message',
                'The response could not be generated right now. Please try again in a moment.'
            );

        $this->assertStringNotContainsString('cURL', $response->getContent());
        $this->assertStringNotContainsString('timed out', $response->getContent());
        $this->assertStringNotContainsString('Gemini', $response->getContent());
        $this->assertStringNotContainsString('Maximum execution time', $response->getContent());

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'hello timeout',
        ]);
        $this->assertDatabaseMissing('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
        ]);

        $customer = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('role', 'customer')
            ->first();
        $this->assertSame(AiRequestOutcome::Timeout->value, data_get($customer?->metadata, 'ai_outcome'));
    }

    public function test_chat_message_connection_timeout_returns_user_friendly_502(): void
    {
        config([
            'ai.gateway.max_retries' => 0,
            'ai.gateway.sleep_enabled' => false,
        ]);

        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API connection error: cURL error 7: Failed to connect',
                outcome: AiRequestOutcome::ConnectionError,
                retryable: true,
                provider: 'gemini',
            ));

        $this->app->instance(AIProviderInterface::class, $provider);

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello connect',
            ])
            ->assertStatus(502)
            ->assertJsonPath(
                'message',
                'The response could not be generated right now. Please try again in a moment.'
            )
            ->assertJsonMissingPath('error');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'role' => 'customer',
            'content' => 'hello connect',
        ]);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_conversation_can_be_created_and_fetched(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $create = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson('/api/chat/conversations');

        $create->assertCreated()
            ->assertJsonPath('channel', 'web')
            ->assertJsonPath('status', 'ai_handling');

        $id = $create->json('id');

        $this->assertDatabaseHas('conversations', [
            'id' => $id,
            'business_id' => $business->id,
        ]);

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->getJson("/api/chat/conversations/{$id}")
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonPath('messages', []);
    }

    public function test_client_supplied_business_id_cannot_reassign_conversation_ownership(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($businessA))
            ->postJson('/api/chat/conversations', [
                'business_id' => $businessB->id,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['business_id']);

        $this->assertSame(0, Conversation::query()->count());
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name = 'Business A', string $slug = 'business-a'): array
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

    private function conversationFor(Business $business): Conversation
    {
        return Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);
    }

    private function seedCatalog(Business $business): void
    {
        (new TestProductSeeder)->run($business);
    }

    /**
     * @return array<string, string>
     */
    private function businessHeaders(Business $business): array
    {
        return [BusinessContext::HEADER_NAME => (string) $business->id];
    }
}
