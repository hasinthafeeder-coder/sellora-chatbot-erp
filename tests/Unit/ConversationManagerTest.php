<?php

namespace Tests\Unit;

use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Models\User;
use Database\Seeders\TestProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

class ConversationManagerTest extends TestCase
{
    use RefreshDatabase;
    use MocksAiProvider;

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

        $this->mockAiProvider(function (string $systemPrompt, string $userMessage, array $options) use ($business): AiProviderResponse {
            $this->assertStringContainsString('tenant sales assistant', $systemPrompt);
            $this->assertStringContainsString("Women's Linen Dress", $systemPrompt);
            $this->assertStringContainsString('LKR', $systemPrompt);
            $this->assertStringContainsString($business->name, $systemPrompt);
            $this->assertSame('pink L thiyenawada?', $userMessage);
            $this->assertCount(2, $options['history']);
            $this->assertSame('user', $options['history'][0]['role']);
            $this->assertSame('model', $options['history'][1]['role']);

            return new AiProviderResponse(
                text: 'Pink L is currently unavailable.',
                provider: 'gemini',
                usage: AiTokenUsage::unavailable(),
            );
        });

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

        $this->mockAiProvider(new \App\Domain\AI\Exceptions\AiGatewayException(
            message: 'boom AIzaSyLeakSecretKey1234567890',
            outcome: \App\Domain\AI\Enums\AiRequestOutcome::ProviderError,
            retryable: false,
            httpStatus: 500,
            provider: 'gemini',
        ));

        $manager = $this->app->make(\App\Domain\Conversations\Services\ConversationManager::class);

        try {
            $manager->handleCustomerMessage($conversation, 'hello');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\App\Domain\AI\Exceptions\AiGatewayException $e) {
            $this->assertStringContainsString('Failed to generate assistant response', $e->getMessage());
            $this->assertStringNotContainsString('AIzaSyLeakSecretKey1234567890', $e->getMessage());
            $this->assertSame(\App\Domain\AI\Enums\AiRequestOutcome::ProviderError, $e->outcome);
            $this->assertSame(500, $e->httpStatus);
        }

        $customer = $conversation->messages()->where('role', 'customer')->first();
        $this->assertNotNull($customer);
        $this->assertTrue((bool) data_get($customer->metadata, 'ai_error'));
        $this->assertSame(500, data_get($customer->metadata, 'ai_http_status'));
        $this->assertNotEmpty(data_get($customer->metadata, 'ai_request_id'));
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
