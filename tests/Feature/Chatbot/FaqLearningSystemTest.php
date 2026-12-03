<?php

namespace Tests\Feature\Chatbot;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\BusinessFaqStatus;
use App\Domain\Chatbot\Enums\PendingFaqQuestionStatus;
use App\Domain\Chatbot\Models\BusinessFaq;
use App\Domain\Chatbot\Models\BusinessFaqPendingQuestion;
use App\Domain\Chatbot\Services\FaqLearningService;
use App\Domain\Chatbot\Services\FaqMatchingService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

class FaqLearningSystemTest extends TestCase
{
    use MocksAiProvider;
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_tenant_cannot_access_another_tenants_faqs_or_pending_questions(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-faq');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-faq');

        $faqB = app(FaqLearningService::class)->createFaq($businessB, [
            'canonical_question' => 'Secret delivery fee?',
            'answer' => 'Secret answer B',
            'activate' => true,
        ], $userB);

        $pendingB = app(FaqLearningService::class)->captureUnansweredQuestion(
            $businessB,
            'Secret pending question from B?',
        );
        $this->assertNotNull($pendingB);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.faqs.index', ['tab' => 'saved']))
            ->assertOk()
            ->assertDontSee('Secret delivery fee?', false)
            ->assertDontSee('Secret answer B', false);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.faqs.index', ['tab' => 'review']))
            ->assertOk()
            ->assertDontSee('Secret pending question from B?', false);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('chatbot.faqs.update', $faqB), [
                'canonical_question' => 'Hijacked',
                'answer' => 'Hijacked answer',
            ])
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.faqs.pending.dismiss', $pendingB))
            ->assertForbidden();

        $this->assertSame('Secret delivery fee?', $faqB->fresh()->canonical_question);
        $this->assertSame(PendingFaqQuestionStatus::Pending, $pendingB->fresh()->status);
    }

    public function test_guest_and_non_member_cannot_mutate_faqs(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-auth');
        $faq = app(FaqLearningService::class)->createFaq($business, [
            'canonical_question' => 'Hours?',
            'answer' => '9-5',
            'activate' => true,
        ], $user);

        $this->get(route('chatbot.faqs.index'))->assertRedirect(route('sign-in'));

        $outsider = User::factory()->create();
        $this->actingAs($outsider)
            ->get(route('chatbot.faqs.index'))
            ->assertForbidden();

        $this->actingAs($outsider)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.faqs.deactivate', $faq))
            ->assertForbidden();
    }

    public function test_owner_can_approve_activate_and_draft_faqs_are_not_used(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-approve');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.faqs.store'), [
                'canonical_question' => 'Colombo delivery charge?',
                'answer' => 'Colombo delivery charge eka Rs. 350.',
                'activate' => '0',
            ])
            ->assertRedirect(route('chatbot.faqs.index', ['tab' => 'saved']));

        $draft = BusinessFaq::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame(BusinessFaqStatus::Draft, $draft->status);

        $conversation = $this->aiConversation($business);
        $this->mockAiProvider(function (): AiProviderResponse {
            return new AiProviderResponse(
                text: "I don't have that information yet.\n[[SELLORA_KNOWLEDGE_GAP:yes]]",
                provider: 'gemini',
            );
        });

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Colombo delivery charge?',
        );

        $this->assertNotSame('Colombo delivery charge eka Rs. 350.', $reply->content);
        $this->assertSame('ai_generated', data_get($reply->metadata, 'answer_source'));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.faqs.activate', $draft))
            ->assertRedirect();

        $this->assertTrue($draft->fresh()->isActive());

        $provider2 = Mockery::mock(AIProviderInterface::class);
        $provider2->shouldReceive('name')->andReturn('gemini');
        $provider2->shouldReceive('supportsVision')->andReturn(false);
        $provider2->shouldReceive('complete')->never();
        $provider2->shouldReceive('generate')->never();
        $this->app->instance(AIProviderInterface::class, $provider2);

        $conversation2 = $this->aiConversation($business);
        $faqReply = app(ConversationManager::class)->handleCustomerMessage(
            $conversation2,
            'Colombo delivery charge?',
        );

        $this->assertSame('Colombo delivery charge eka Rs. 350.', $faqReply->content);
        $this->assertSame('approved_faq', data_get($faqReply->metadata, 'outcome'));
        $this->assertSame('approved_faq', data_get($faqReply->metadata, 'answer_source'));
        $this->assertSame($draft->id, data_get($faqReply->metadata, 'faq_id'));
        $this->assertSame(1, $draft->fresh()->usage_count);
    }

    public function test_knowledge_gap_captures_pending_and_dedupes_occurrences(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-capture');
        $conversation = $this->aiConversation($business);

        $this->mockAiProvider(function (): AiProviderResponse {
            return new AiProviderResponse(
                text: "Sorry, I don't have confirmed information about that yet.\n[[SELLORA_KNOWLEDGE_GAP:yes]]",
                provider: 'gemini',
            );
        });

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Do you deliver to Jaffna on Sundays?',
        );

        $this->assertStringNotContainsString('SELLORA_KNOWLEDGE_GAP', $assistant->content);
        $this->assertTrue((bool) data_get($assistant->metadata, 'knowledge_gap'));

        $pending = BusinessFaqPendingQuestion::query()
            ->where('business_id', $business->id)
            ->where('status', PendingFaqQuestionStatus::Pending->value)
            ->first();

        $this->assertNotNull($pending);
        $this->assertSame(1, $pending->occurrence_count);

        $conversation2 = $this->aiConversation($business);
        app(ConversationManager::class)->handleCustomerMessage(
            $conversation2,
            'Do you deliver to Jaffna on Sundays?',
        );

        $this->assertSame(1, BusinessFaqPendingQuestion::query()->where('business_id', $business->id)->count());
        $this->assertSame(2, $pending->fresh()->occurrence_count);
    }

    public function test_answered_questions_and_small_talk_do_not_create_pending_records(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-skip');
        $conversation = $this->aiConversation($business);

        $this->mockAiProvider(function (): AiProviderResponse {
            return new AiProviderResponse(
                text: "We are open Mon-Sat 10-18.\n[[SELLORA_KNOWLEDGE_GAP:no]]",
                provider: 'gemini',
            );
        });

        app(ConversationManager::class)->handleCustomerMessage($conversation, 'What are your opening hours?');

        $this->assertSame(0, BusinessFaqPendingQuestion::query()->where('business_id', $business->id)->count());

        $greetingConversation = $this->aiConversation($business);
        $this->mockAiProvider(function (): AiProviderResponse {
            return new AiProviderResponse(
                text: "Hello! How can I help?\n[[SELLORA_KNOWLEDGE_GAP:no]]",
                provider: 'gemini',
            );
        });
        app(ConversationManager::class)->handleCustomerMessage($greetingConversation, 'hi');

        $this->assertSame(0, BusinessFaqPendingQuestion::query()->where('business_id', $business->id)->count());

        // Even if a model incorrectly marks small talk as a gap, capture must skip greetings.
        $gapGreeting = $this->aiConversation($business);
        $this->mockAiProvider(function (): AiProviderResponse {
            return new AiProviderResponse(
                text: "Hello!\n[[SELLORA_KNOWLEDGE_GAP:yes]]",
                provider: 'gemini',
            );
        });
        app(ConversationManager::class)->handleCustomerMessage($gapGreeting, 'hello');

        $this->assertSame(0, BusinessFaqPendingQuestion::query()->where('business_id', $business->id)->count());
    }

    public function test_handover_suppresses_ai_and_does_not_capture_pending_questions(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-handover');
        $conversation = $this->aiConversation($business);

        app(HumanHandoverService::class)->requestHandover(
            $conversation,
            HandoverReason::StaffTakeover,
            $user,
        );

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->never();
        $provider->shouldReceive('generate')->never();
        $this->app->instance(AIProviderInterface::class, $provider);

        $message = app(ConversationManager::class)->handleCustomerMessage(
            $conversation->fresh(),
            'What is your Colombo delivery fee?',
        );

        $this->assertSame('system', $message->role);
        $this->assertTrue((bool) data_get($message->metadata, 'ai_suppressed'));
        $this->assertSame(0, BusinessFaqPendingQuestion::query()->count());
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
    }

    public function test_ambiguous_or_unrelated_questions_do_not_receive_incorrect_faq_answers(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-match');
        $learning = app(FaqLearningService::class);

        $learning->createFaq($business, [
            'canonical_question' => 'Colombo delivery charge eka kiyada?',
            'answer' => 'Colombo delivery charge eka Rs. 350.',
            'activate' => true,
        ], $user);

        $learning->createFaq($business, [
            'canonical_question' => 'Kandy delivery charge eka kiyada?',
            'answer' => 'Kandy delivery charge eka Rs. 500.',
            'activate' => true,
        ], $user);

        $match = app(FaqMatchingService::class)->match($business, 'What is your return policy for damaged items?');
        $this->assertFalse($match->matched());

        // Near-tie on similar delivery questions should not arbitrarily pick one.
        $ambiguous = app(FaqMatchingService::class)->match(
            $business,
            'delivery charge eka kiyada?'
        );
        $this->assertFalse($ambiguous->matched());
    }

    public function test_exact_and_normalized_faq_matching_works_per_tenant(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-faq-exact');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-faq-exact');
        $learning = app(FaqLearningService::class);

        $learning->createFaq($businessA, [
            'canonical_question' => 'Colombo walata delivery charge eka kiyada?',
            'answer' => 'Rs. 350 for Colombo.',
            'activate' => true,
        ], $userA);

        $learning->createFaq($businessB, [
            'canonical_question' => 'Colombo walata delivery charge eka kiyada?',
            'answer' => 'Rs. 999 for Shop B.',
            'activate' => true,
        ], $userB);

        $matchA = app(FaqMatchingService::class)->match(
            $businessA,
            '  COLOMBO walata delivery charge eka kiyada??? '
        );
        $this->assertTrue($matchA->matched());
        $this->assertSame('Rs. 350 for Colombo.', $matchA->faq?->answer);

        $matchB = app(FaqMatchingService::class)->match(
            $businessB,
            'Colombo walata delivery charge eka kiyada?'
        );
        $this->assertTrue($matchB->matched());
        $this->assertSame('Rs. 999 for Shop B.', $matchB->faq?->answer);
    }

    public function test_editing_active_faq_demotes_to_draft_until_reapproved(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-edit');
        $faq = app(FaqLearningService::class)->createFaq($business, [
            'canonical_question' => 'COD available?',
            'answer' => 'Yes, COD is available.',
            'activate' => true,
        ], $user);

        $updated = app(FaqLearningService::class)->updateFaq($faq, [
            'canonical_question' => 'COD available?',
            'answer' => 'COD is available inside Colombo only.',
        ], $business);

        $this->assertSame(BusinessFaqStatus::Draft, $updated->status);
        $this->assertNull($updated->approved_at);

        $this->mockAiProvider(function (): AiProviderResponse {
            return new AiProviderResponse(
                text: "I don't have confirmed COD details.\n[[SELLORA_KNOWLEDGE_GAP:yes]]",
                provider: 'gemini',
            );
        });

        $reply = app(ConversationManager::class)->handleCustomerMessage(
            $this->aiConversation($business),
            'COD available?',
        );
        $this->assertNotSame('COD is available inside Colombo only.', $reply->content);
        $this->assertSame('ai_generated', data_get($reply->metadata, 'answer_source'));
    }

    public function test_faq_reply_is_not_ai_usage_billable(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-billing');

        $plan = app(BillingPlanService::class)->createPlan([
            'code' => 'faq_billing_plan',
            'name' => 'FAQ Billing Plan',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => 100,
            'extra_unit_rate' => '2.00',
            'currency' => 'LKR',
        ]);
        app(BillingPlanService::class)->assignPlanToBusiness($business, $plan);

        app(FaqLearningService::class)->createFaq($business, [
            'canonical_question' => 'Do you ship to Galle?',
            'answer' => 'Yes, we ship to Galle.',
            'activate' => true,
        ], $user);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->never();
        $provider->shouldReceive('generate')->never();
        $this->app->instance(AIProviderInterface::class, $provider);

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $this->aiConversation($business),
            'Do you ship to Galle?',
        );

        $this->assertSame('approved_faq', data_get($assistant->metadata, 'outcome'));
        $this->assertSame(
            0,
            AiUsageLedgerEntry::query()
                ->where('business_id', $business->id)
                ->where('processing_outcome', UsageProcessingOutcome::Recorded->value)
                ->count()
        );
    }

    public function test_pending_answer_and_dismiss_workflows(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-workflow');
        $pending = app(FaqLearningService::class)->captureUnansweredQuestion(
            $business,
            'Is gift wrapping free?',
        );
        $this->assertNotNull($pending);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.faqs.pending.answer', $pending), [
                'answer' => 'Gift wrapping is free for orders above LKR 5000.',
                'action' => 'activate',
            ])
            ->assertRedirect();

        $this->assertSame(PendingFaqQuestionStatus::Answered, $pending->fresh()->status);
        $faq = BusinessFaq::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertTrue($faq->isActive());

        $pending2 = app(FaqLearningService::class)->captureUnansweredQuestion(
            $business,
            'Do you offer same-day delivery to Mars?',
        );
        $this->assertNotNull($pending2);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.faqs.pending.dismiss', $pending2))
            ->assertRedirect();

        $this->assertSame(PendingFaqQuestionStatus::Dismissed, $pending2->fresh()->status);
        $this->assertNull($pending2->fresh()->linked_faq_id);
    }

    public function test_archived_faqs_are_not_matched(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-faq-archive');
        $faq = app(FaqLearningService::class)->createFaq($business, [
            'canonical_question' => 'Do you accept cheques?',
            'answer' => 'No, we do not accept cheques.',
            'activate' => true,
        ], $user);

        app(FaqLearningService::class)->archive($faq, $business);

        $match = app(FaqMatchingService::class)->match($business, 'Do you accept cheques?');
        $this->assertFalse($match->matched());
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

    private function aiConversation(Business $business): Conversation
    {
        return Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
        ]);
    }
}
