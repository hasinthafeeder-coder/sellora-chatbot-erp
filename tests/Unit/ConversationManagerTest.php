<?php

namespace Tests\Unit;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Services\SalesAssistantService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Models\User;
use Database\Seeders\TestProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ConversationManagerTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_coordinates_history_product_knowledge_and_provider(): void
    {
        $business = $this->establishCatalogContext();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $conversation->messages()->create([
            'role' => 'customer',
            'content' => 'hi',
        ]);
        $conversation->messages()->create([
            'role' => 'assistant',
            'content' => 'Hello! How can I help?',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('generate')
            ->once()
            ->withArgs(function (string $systemPrompt, string $userMessage, array $options) use ($business): bool {
                $this->assertStringContainsString('tenant sales assistant', $systemPrompt);
                $this->assertStringContainsString("Women's Linen Dress", $systemPrompt);
                $this->assertStringContainsString('LKR', $systemPrompt);
                $this->assertStringContainsString($business->name, $systemPrompt);
                $this->assertSame('pink L thiyenawada?', $userMessage);
                $this->assertCount(2, $options['history']);
                $this->assertSame('user', $options['history'][0]['role']);
                $this->assertSame('model', $options['history'][1]['role']);

                return true;
            })
            ->andReturn('Pink L is currently unavailable.');

        $this->app->instance(AIProviderInterface::class, $provider);

        $manager = $this->app->make(\App\Domain\Conversations\Services\ConversationManager::class);

        $assistant = $manager->handleCustomerMessage($conversation, 'pink L thiyenawada?');

        $this->assertSame('assistant', $assistant->role);
        $this->assertSame('Pink L is currently unavailable.', $assistant->content);
        $this->assertSame('gemini', data_get($assistant->metadata, 'provider'));
        $this->assertNotEmpty(data_get($assistant->metadata, 'request_id'));
        $this->assertSame(4, $conversation->messages()->count());
    }

    public function test_marks_customer_message_when_provider_fails(): void
    {
        $business = $this->establishCatalogContext();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('generate')
            ->once()
            ->andThrow(new RuntimeException('boom AIzaSyLeakSecretKey1234567890'));

        $this->app->instance(AIProviderInterface::class, $provider);

        $manager = $this->app->make(\App\Domain\Conversations\Services\ConversationManager::class);

        try {
            $manager->handleCustomerMessage($conversation, 'hello');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Failed to generate assistant response', $e->getMessage());
            $this->assertStringNotContainsString('AIzaSyLeakSecretKey1234567890', $e->getMessage());
        }

        $customer = $conversation->messages()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertTrue((bool) data_get($customer->metadata, 'ai_error'));
        $this->assertStringNotContainsString(
            'AIzaSyLeakSecretKey1234567890',
            (string) data_get($customer->metadata, 'ai_error_message')
        );
        $this->assertSame(0, $conversation->messages()->where('role', 'assistant')->count());
    }

    private function establishCatalogContext(): \App\Domain\Businesses\Models\Business
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Catalog Shop',
            'slug' => 'catalog-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
        app(BusinessContext::class)->resolve($user, $business->id);
        (new TestProductSeeder)->run($business);

        return $business;
    }
}
