<?php

namespace Tests\Feature\Conversations;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\ConversationEventType;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\ConversationEvent;
use App\Domain\Conversations\Models\Message;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ConversationInboxHandoverTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_member_can_list_only_own_business_conversations(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $own = Conversation::query()->create([
            'business_id' => $businessA->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
            'customer_name' => 'Nimal A',
        ]);
        Conversation::query()->create([
            'business_id' => $businessB->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
            'customer_name' => 'Secret B',
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('conversations'))
            ->assertOk()
            ->assertSee('Conversation inbox', false)
            ->assertSee('Nimal A', false)
            ->assertDontSee('Secret B', false);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('conversations.show', $own))
            ->assertOk()
            ->assertSee('Nimal A', false);
    }

    public function test_tenant_cannot_manage_another_tenants_conversation(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        $foreign = Conversation::query()->create([
            'business_id' => $businessB->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'customer_name' => 'Foreign',
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('conversations.show', $foreign))
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('conversations.takeover', $foreign))
            ->assertForbidden();
    }

    public function test_handover_suppresses_subsequent_automatic_ai_replies(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
        ]);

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
            'Still need help with size'
        );

        $this->assertSame('system', $message->role);
        $this->assertTrue((bool) data_get($message->metadata, 'ai_suppressed'));
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertFalse($conversation->fresh()->allowsAutomaticAiReplies());
    }

    public function test_repeated_handover_requests_do_not_conflict_or_duplicate_state(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
        ]);

        $handover = app(HumanHandoverService::class);
        $first = $handover->requestHandover($conversation, HandoverReason::CustomerRequested, $user);
        $second = $handover->requestHandover($conversation->fresh(), HandoverReason::AiUncertain, $user);

        $this->assertSame(ConversationStatus::NeedsHuman, $second->status);
        $this->assertSame(HandoverReason::CustomerRequested, $second->handover_reason);
        $this->assertSame(1, ConversationEvent::query()
            ->where('conversation_id', $conversation->id)
            ->where('event_type', ConversationEventType::HandoverRequested)
            ->count());
        $this->assertSame($first->id, $second->id);
    }

    public function test_agent_can_claim_reply_note_resume_resolve_and_reopen(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
            'customer_name' => 'Ayesha',
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.claim', $conversation))
            ->assertRedirect(route('conversations.show', $conversation));

        $conversation->refresh();
        $this->assertSame(ConversationStatus::Assigned, $conversation->status);
        $this->assertSame($user->id, $conversation->assigned_to_user_id);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.reply', $conversation), [
                'content' => 'We can help with that size.',
            ])
            ->assertRedirect();

        $reply = Message::query()->where('role', 'human')->first();
        $this->assertNotNull($reply);
        $this->assertSame(MessageVisibility::Customer, $reply->visibility);
        $this->assertSame('local_only', $reply->delivery_status?->value ?? data_get($reply->metadata, 'delivery'));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.notes', $conversation), [
                'content' => 'Customer prefers Sinhala.',
            ])
            ->assertRedirect();

        $note = Message::query()->where('visibility', MessageVisibility::Internal)->first();
        $this->assertNotNull($note);
        $this->assertTrue((bool) data_get($note->metadata, 'internal_note'));

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('We can help with that size.', false)
            ->assertSee('Customer prefers Sinhala.', false)
            ->assertSee('Local only', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.resume-ai', $conversation))
            ->assertRedirect();

        $this->assertSame(ConversationStatus::AiHandling, $conversation->fresh()->status);
        $this->assertTrue($conversation->fresh()->allowsAutomaticAiReplies());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.resolve', $conversation))
            ->assertRedirect();

        $this->assertSame(ConversationStatus::Resolved, $conversation->fresh()->status);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('conversations.reopen', $conversation))
            ->assertRedirect();

        $this->assertSame(ConversationStatus::NeedsHuman, $conversation->fresh()->status);
        $this->assertTrue($conversation->fresh()->needs_human);
    }

    public function test_customer_human_request_triggers_handover_deterministically(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('complete')->never();
        $provider->shouldReceive('generate')->never();
        $this->app->instance(AIProviderInterface::class, $provider);

        $message = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Please let me speak to a human agent'
        );

        $this->assertTrue((bool) data_get($message->metadata, 'ai_suppressed'));
        $this->assertSame(ConversationStatus::NeedsHuman, $conversation->fresh()->status);
        $this->assertSame(HandoverReason::CustomerRequested, $conversation->fresh()->handover_reason);
    }

    public function test_control_center_counts_reflect_persisted_records(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
        ]);
        Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::NeedsHuman,
            'needs_human' => true,
        ]);
        Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::Assigned,
            'needs_human' => true,
            'assigned_to_user_id' => $user->id,
            'assigned_at' => now(),
        ]);
        Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::Resolved,
            'needs_human' => false,
            'resolved_at' => now(),
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee(route('conversations', ['needs_human' => '1']), false)
            ->assertSee(route('conversations', ['status' => 'assigned']), false)
            ->assertSee(route('conversations', ['status' => 'resolved']), false);

        $html = $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->getContent();

        $this->assertMatchesRegularExpression('/>\s*4\s*</', $html);
    }

    public function test_unauthenticated_inbox_redirects_to_sign_in(): void
    {
        $this->get(route('conversations'))->assertRedirect(route('sign-in'));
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
}
