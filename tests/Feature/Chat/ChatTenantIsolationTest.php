<?php

namespace Tests\Feature\Chat;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductKnowledgeService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class ChatTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_active_member_can_use_business_chat(): void
    {
        [$user, $business] = $this->memberWithBusiness('Business A', 'business-a');

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson('/api/chat/conversations')
            ->assertCreated()
            ->assertJsonPath('status', 'ai_handling');
    }

    public function test_user_cannot_establish_foreign_business_chat_context(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $this->actingAs($userA)
            ->withHeaders($this->businessHeaders($businessB))
            ->postJson('/api/chat/conversations')
            ->assertForbidden();
    }

    public function test_conversation_isolation_for_show_and_message(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $conversationA = $this->conversationFor($businessA);
        $conversationB = $this->conversationFor($businessB);

        $this->fakeAiProvider();

        // Allowed: own conversations
        $this->actingAs($userA)
            ->withHeaders($this->businessHeaders($businessA))
            ->getJson("/api/chat/conversations/{$conversationA->id}")
            ->assertOk()
            ->assertJsonPath('id', $conversationA->id);

        $this->actingAs($userB)
            ->withHeaders($this->businessHeaders($businessB))
            ->getJson("/api/chat/conversations/{$conversationB->id}")
            ->assertOk()
            ->assertJsonPath('id', $conversationB->id);

        $this->actingAs($userA)
            ->withHeaders($this->businessHeaders($businessA))
            ->postJson("/api/chat/conversations/{$conversationA->id}/messages", [
                'message' => 'hello from A',
            ])
            ->assertCreated();

        $this->actingAs($userB)
            ->withHeaders($this->businessHeaders($businessB))
            ->postJson("/api/chat/conversations/{$conversationB->id}/messages", [
                'message' => 'hello from B',
            ])
            ->assertCreated();

        // Denied: cross-tenant IDOR read/write
        $this->actingAs($userA)
            ->withHeaders($this->businessHeaders($businessA))
            ->getJson("/api/chat/conversations/{$conversationB->id}")
            ->assertForbidden();

        $this->actingAs($userB)
            ->withHeaders($this->businessHeaders($businessB))
            ->getJson("/api/chat/conversations/{$conversationA->id}")
            ->assertForbidden();

        $this->actingAs($userA)
            ->withHeaders($this->businessHeaders($businessA))
            ->postJson("/api/chat/conversations/{$conversationB->id}/messages", [
                'message' => 'cross tenant write',
            ])
            ->assertForbidden();

        $this->actingAs($userB)
            ->withHeaders($this->businessHeaders($businessB))
            ->postJson("/api/chat/conversations/{$conversationA->id}/messages", [
                'message' => 'cross tenant write',
            ])
            ->assertForbidden();
    }

    public function test_created_conversation_is_assigned_to_resolved_business_context(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);

        $response = $this->actingAs($user)
            ->withHeaders($this->businessHeaders($businessA))
            ->postJson('/api/chat/conversations');

        $response->assertCreated();

        $this->assertDatabaseHas('conversations', [
            'id' => $response->json('id'),
            'business_id' => $businessA->id,
        ]);

        $this->assertDatabaseMissing('conversations', [
            'id' => $response->json('id'),
            'business_id' => $businessB->id,
        ]);
    }

    public function test_product_knowledge_is_isolated_per_business(): void
    {
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');

        $this->createProductWithVariant($businessA, 'PROD-A', 'Product A', 'VAR-A');
        $this->createProductWithVariant($businessB, 'PROD-B', 'Product B', 'VAR-B');

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $context = app(BusinessContext::class);

        $context->resolve($userA, $businessA->id);
        $catalogA = app(ProductKnowledgeService::class)->authoritativeCatalog();
        $namesA = collect($catalogA['products'])->pluck('name')->all();
        $this->assertContains('Product A', $namesA);
        $this->assertNotContains('Product B', $namesA);
        $skusA = collect($catalogA['products'])->flatMap(fn (array $p) => collect($p['variants'])->pluck('sku'))->all();
        $this->assertContains('VAR-A', $skusA);
        $this->assertNotContains('VAR-B', $skusA);

        $context->clear();
        $context->resolve($userB, $businessB->id);
        $catalogB = app(ProductKnowledgeService::class)->authoritativeCatalog();
        $namesB = collect($catalogB['products'])->pluck('name')->all();
        $this->assertContains('Product B', $namesB);
        $this->assertNotContains('Product A', $namesB);
        $skusB = collect($catalogB['products'])->flatMap(fn (array $p) => collect($p['variants'])->pluck('sku'))->all();
        $this->assertContains('VAR-B', $skusB);
        $this->assertNotContains('VAR-A', $skusB);
    }

    public function test_chat_endpoints_are_rate_limited(): void
    {
        config(['ai.chat_rate_limit_per_minute' => 3]);

        [$user, $business] = $this->memberWithBusiness();

        RateLimiter::clear('chat:'.$user->id);

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)
                ->withHeaders($this->businessHeaders($business))
                ->postJson('/api/chat/conversations')
                ->assertCreated();
        }

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->postJson('/api/chat/conversations')
            ->assertStatus(429);
    }

    public function test_orphan_conversation_without_business_is_inaccessible(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $orphan = Conversation::query()->create([
            'business_id' => null,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->actingAs($user)
            ->withHeaders($this->businessHeaders($business))
            ->getJson("/api/chat/conversations/{$orphan->id}")
            ->assertForbidden();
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

    /**
     * @return array<string, string>
     */
    private function businessHeaders(Business $business): array
    {
        return [BusinessContext::HEADER_NAME => (string) $business->id];
    }

    private function fakeAiProvider(string $reply = 'OK'): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt) use ($reply) {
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

    private function createProductWithVariant(
        Business $business,
        string $productSku,
        string $productName,
        string $variantSku,
    ): void {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => $productSku,
            'name' => $productName,
            'description' => $productName.' description',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $variantSku,
            'name' => $productName.' Variant',
            'attributes' => ['colour' => 'Blue', 'size' => 'M'],
            'price' => 1000,
            'is_available' => true,
        ]);

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 5,
            'reason' => 'Chat isolation test stock',
            'idempotency_key' => 'chat-test-stock:'.$variantSku,
        ]);
    }
}
