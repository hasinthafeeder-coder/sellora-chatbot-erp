<?php

namespace Tests\Feature\Chat;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Database\Seeders\TestProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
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
        $provider->shouldReceive('generate')
            ->once()
            ->withArgs(function (string $systemPrompt, string $userMessage, array $options): bool {
                return str_contains($systemPrompt, "Women's Linen Dress")
                    && str_contains($systemPrompt, 'Authoritative business and product knowledge')
                    && $userMessage === 'black colour eka thiyenawada?'
                    && array_key_exists('history', $options);
            })
            ->andReturn('Ow, Black colour eka thiyenawa. Size eka mokadda?');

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
        [$user, $business] = $this->memberWithBusiness();
        $conversation = $this->conversationFor($business);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('generate')
            ->once()
            ->andThrow(new \RuntimeException('Gemini API request failed: 500 secret-key-xyz'));

        $this->app->instance(AIProviderInterface::class, $provider);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => 'hello',
            ]);

        $response->assertStatus(502)
            ->assertJsonPath('message', 'The assistant could not generate a reply.')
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
