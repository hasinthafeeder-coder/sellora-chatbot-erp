<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Services\FaqLearningService;
use App\Domain\Chatbot\Services\SalesAssistantService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class CustomerReplyLanguageTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'owner';

    public function test_matching_reply_is_kept_without_a_second_sales_call(): void
    {
        $business = $this->business('lang-keep');
        $salesCalls = 0;
        $this->mockSalesReplies(['Yes, they are in stock.'], $salesCalls);

        $result = app(SalesAssistantService::class)->generateReply($business, 'Do you have headphones?');

        $this->assertTrue($result->success);
        $this->assertSame('Yes, they are in stock.', $result->reply);
        $this->assertSame(1, $salesCalls);
        $this->assertFalse((bool) ($result->attribution['language_regenerated'] ?? false));
    }

    public function test_wrong_script_is_regenerated_once(): void
    {
        $business = $this->business('lang-regen');
        $salesCalls = 0;
        $this->mockSalesReplies([
            'Yes, they are in stock.',
            'ඔව්, තියෙනවා.',
        ], $salesCalls);

        $result = app(SalesAssistantService::class)->generateReply($business, 'මට හෙඩ්ෆෝන් එකක් ඕන');

        $this->assertTrue($result->success);
        $this->assertSame('ඔව්, තියෙනවා.', $result->reply);
        $this->assertSame(2, $salesCalls);
        $this->assertTrue((bool) $result->attribution['language_regenerated']);
    }

    public function test_second_language_failure_hands_the_chat_to_staff(): void
    {
        [, $business] = $this->memberWithBusiness('Lang Shop', 'lang-handover');
        $conversation = $this->conversation($business);
        $salesCalls = 0;
        $this->mockSalesReplies([
            'Yes, they are in stock.',
            'Still in English.',
        ], $salesCalls);

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'මට හෙඩ්ෆෝන් එකක් ඕන',
        );

        $this->assertSame(2, $salesCalls);
        $this->assertSame('system', $reply->role);
        $this->assertSame('A human teammate will continue this conversation. Automated AI replies are paused.', $reply->content);
        $this->assertTrue((bool) data_get($reply->metadata, 'language_mismatch'));
        $this->assertSame(ConversationStatus::NeedsHuman, $conversation->fresh()->status);
        $this->assertSame(HandoverReason::AiUncertain, $conversation->fresh()->handover_reason);
        $this->assertSame(0, $conversation->messages()->where('role', 'assistant')->count());
    }

    public function test_tamil_customer_may_receive_a_tamil_reply(): void
    {
        $business = $this->business('lang-tamil');
        $salesCalls = 0;
        $this->mockSalesReplies(['ஆம், இருக்கு.'], $salesCalls);

        $result = app(SalesAssistantService::class)->generateReply($business, 'ஹெட்ஃபோன் இருக்கா?');

        $this->assertTrue($result->success);
        $this->assertSame('ஆம், இருக்கு.', $result->reply);
        $this->assertSame(1, $salesCalls);
    }

    public function test_kannada_reply_is_rejected_even_after_regenerate(): void
    {
        $business = $this->business('lang-kannada');
        $salesCalls = 0;
        $this->mockSalesReplies(['ಹೌದು, ಇದೆ.', 'ಹೌದು, ಇದೆ.'], $salesCalls);

        $result = app(SalesAssistantService::class)->generateReply($business, 'Do you have headphones?');

        $this->assertTrue($result->failed());
        $this->assertSame('language_mismatch', $result->attribution['outcome']);
        $this->assertSame(2, $salesCalls);
    }

    public function test_this_business_product_name_may_keep_its_own_script(): void
    {
        $business = $this->business('lang-product');
        $this->createProduct($business, 'SONY-SI', 'සෝනි හෙඩ්ෆෝන්');
        $salesCalls = 0;
        $this->mockSalesReplies(['Yes, සෝනි හෙඩ්ෆෝන් is in stock.'], $salesCalls);

        $result = app(SalesAssistantService::class)->generateReply($business, 'Do you have headphones?');

        $this->assertTrue($result->success);
        $this->assertSame('Yes, සෝනි හෙඩ්ෆෝන් is in stock.', $result->reply);
        $this->assertSame(1, $salesCalls);
    }

    public function test_other_business_product_name_is_not_ignored_by_the_language_check(): void
    {
        $businessA = $this->business('lang-a');
        $businessB = $this->business('lang-b');
        $this->createProduct($businessA, 'A-ONLY', 'Shop A Headphones');
        $this->createProduct($businessB, 'B-ONLY', 'கடை ஆ ஹெட்ஃபோன்');

        $salesCalls = 0;
        $this->mockSalesReplies([
            'Yes, கடை ஆ ஹெட்ஃபோன் is in stock.',
            'Yes, Shop A Headphones are in stock.',
        ], $salesCalls);

        $result = app(SalesAssistantService::class)->generateReply($businessA, 'Do you have headphones?');

        $this->assertTrue($result->success);
        $this->assertSame('Yes, Shop A Headphones are in stock.', $result->reply);
        $this->assertSame(2, $salesCalls);
        $this->assertStringNotContainsString('கடை ஆ ஹெட்ஃபோன்', $result->reply);
    }

    public function test_faq_answer_in_the_wrong_script_falls_through_to_ai(): void
    {
        [$user, $business] = $this->memberWithBusiness('Lang FAQ', 'lang-faq');
        app(FaqLearningService::class)->createFaq($business, [
            'canonical_question' => 'මට හෙඩ්ෆෝන් එකක් ඕනද?',
            'answer' => 'Yes, they are in stock.',
            'activate' => true,
        ], $user);

        $salesCalls = 0;
        $this->mockSalesReplies(['ඔව්, තියෙනවා.'], $salesCalls);
        $conversation = $this->conversation($business);

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'මට හෙඩ්ෆෝන් එකක් ඕනද?',
        );

        $this->assertSame('assistant', $reply->role);
        $this->assertSame('ඔව්, තියෙනවා.', $reply->content);
        $this->assertSame(1, $salesCalls);
        $this->assertNotSame('approved_faq', data_get($reply->metadata, 'outcome'));
    }

    /**
     * @param  list<string>  $salesReplies
     */
    private function mockSalesReplies(array $salesReplies, int &$salesCalls): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->andReturnUsing(
            function (string $systemPrompt) use ($salesReplies, &$salesCalls): AiProviderResponse {
                if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                    return AiProviderTestResponses::notReadyExtraction();
                }

                $index = $salesCalls;
                $salesCalls++;
                $text = $salesReplies[$index] ?? $salesReplies[array_key_last($salesReplies)];

                return new AiProviderResponse(
                    text: $text,
                    provider: 'gemini',
                    model: (string) config('ai.gemini.model', 'gemini-3.6-flash'),
                );
            }
        );
        $provider->shouldReceive('generate')->andReturnUsing(function (...$args) use ($provider) {
            return $provider->complete(...$args)->text;
        });

        $this->app->instance(AIProviderInterface::class, $provider);
        $this->app->forgetInstance(\App\Domain\AI\Contracts\AiGatewayInterface::class);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = $this->business($slug, $name);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }

    private function business(string $slug, ?string $name = null): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name ?? $slug,
            'slug' => $slug,
        ]);
    }

    private function conversation(Business $business): Conversation
    {
        return Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
        ]);
    }

    private function createProduct(Business $business, string $sku, string $name): void
    {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => $sku,
            'name' => $name,
            'description' => $name,
            'is_active' => true,
        ]);

        ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku.'-V1',
            'name' => 'Default',
            'attributes' => ['colour' => 'black', 'size' => 'M'],
            'price' => '15900.00',
            'cost_price' => '9000.00',
            'is_available' => true,
        ]);
    }
}
