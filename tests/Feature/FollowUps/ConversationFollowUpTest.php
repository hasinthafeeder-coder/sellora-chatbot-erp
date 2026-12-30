<?php

namespace Tests\Feature\FollowUps;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\MessageDeliveryStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\FollowUps\Enums\FollowUpStatus;
use App\Domain\FollowUps\Models\ConversationFollowUp;
use App\Domain\FollowUps\Services\ConversationFollowUpService;
use App\Domain\FollowUps\Services\FollowUpSettingsService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Support\ActivatesChatbot;
use Tests\TestCase;

class ConversationFollowUpTest extends TestCase
{
    use ActivatesChatbot;
    use RefreshDatabase;

    public function test_settings_can_be_saved_and_follow_up_cancels_on_customer_reply(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->put(route('follow-ups.settings.update'), [
                'is_enabled' => '1',
                'delay_minutes' => 30,
                'max_follow_ups' => 1,
                'message_template' => 'Still need help with your order?',
                'working_hours_start' => '09:00',
                'working_hours_end' => '18:00',
                'cancel_on_order' => '1',
            ])
            ->assertRedirect(route('follow-ups.settings'));

        $setting = app(FollowUpSettingsService::class)->forBusiness($business);
        $this->assertTrue($setting->is_enabled);
        $this->assertSame(30, $setting->delay_minutes);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'external_id' => '94770000000',
            'status' => ConversationStatus::AiHandling->value,
            'last_customer_inbound_at' => now()->subHours(2),
            'follow_up_eligible_at' => now()->subHours(2),
            'platform_connection_id' => null,
        ]);

        $followUp = ConversationFollowUp::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'sequence' => 1,
            'status' => FollowUpStatus::Scheduled->value,
            'scheduled_at' => now()->subMinute(),
            'idempotency_key' => 'followup-test-1',
        ]);

        app(ConversationFollowUpService::class)->markCustomerActivity($conversation->fresh());

        $followUp->refresh();
        $this->assertSame(FollowUpStatus::Cancelled, $followUp->status);
        $this->assertSame('customer_replied', $followUp->cancel_reason);
    }

    public function test_dispatch_respects_outbound_kill_switch_and_stays_idempotent(): void
    {
        config(['sellora.notifications.order_lifecycle_outbound_enabled' => false]);

        [$user, $business] = $this->memberWithBusiness();
        app(FollowUpSettingsService::class)->update($business, [
            'is_enabled' => true,
            'delay_minutes' => 15,
            'max_follow_ups' => 1,
            'message_template' => 'Checking in — reply anytime.',
            'cancel_on_order' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'external_id' => '94771111111',
            'status' => ConversationStatus::AiHandling->value,
            'last_customer_inbound_at' => now()->subHours(3),
            'follow_up_eligible_at' => now()->subHours(3),
        ]);

        $service = app(ConversationFollowUpService::class);
        $first = $service->scheduleIfEligible($conversation, CarbonImmutable::now('Asia/Colombo'));
        $this->assertNotNull($first);
        $this->assertSame(FollowUpStatus::Scheduled, $first->status);

        $second = $service->scheduleIfEligible($conversation, CarbonImmutable::now('Asia/Colombo'));
        $this->assertSame($first->id, $second?->id);

        $first->forceFill(['scheduled_at' => now()->subMinute()])->save();
        $result = $service->dispatchDue($first->fresh());

        $this->assertSame(FollowUpStatus::Skipped, $result->status);
        $this->assertSame('outbound_kill_switch', $result->cancel_reason);
        $this->assertNotNull($result->sent_message_id);

        $message = Message::query()->find($result->sent_message_id);
        $this->assertNotNull($message);
        $this->assertSame(MessageDeliveryStatus::LocalOnly, $message->delivery_status);
        $this->assertNull($message->provider_message_id);

        $again = $service->dispatchDue($result->fresh());
        $this->assertSame(FollowUpStatus::Skipped, $again->status);
        $this->assertSame($result->sent_message_id, $again->sent_message_id);
    }

    public function test_dispatch_queues_outbound_only_when_kill_switch_enabled(): void
    {
        config(['sellora.notifications.order_lifecycle_outbound_enabled' => true]);
        Queue::fake();

        [$user, $business] = $this->memberWithBusiness('Outbound Shop', 'outbound-follow-shop');

        $connection = PlatformConnection::query()->create([
            'business_id' => $business->id,
            'platform' => PlatformIdentifier::WhatsappBusiness->value,
            'external_account_id' => 'phone-1',
            'display_name' => 'WA',
            'status' => PlatformConnectionStatus::Connected->value,
            'credentials' => ['access_token' => 'test-token'],
            'outbound_enabled' => true,
        ]);

        app(FollowUpSettingsService::class)->update($business, [
            'is_enabled' => true,
            'delay_minutes' => 15,
            'max_follow_ups' => 1,
            'message_template' => 'Checking in — reply anytime.',
            'cancel_on_order' => true,
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => PlatformIdentifier::WhatsappBusiness->value,
            'external_id' => '94773333333',
            'status' => ConversationStatus::AiHandling->value,
            'last_customer_inbound_at' => now()->subHour(),
            'follow_up_eligible_at' => now()->subHours(2),
            'platform_connection_id' => $connection->id,
        ]);

        $followUp = ConversationFollowUp::query()->create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'sequence' => 1,
            'status' => FollowUpStatus::Scheduled->value,
            'scheduled_at' => now()->subMinute(),
            'idempotency_key' => 'followup-outbound-1',
        ]);

        $dispatcher = Mockery::mock(WhatsAppOutboundDispatcher::class);
        $dispatcher->shouldReceive('queueIfApplicable')
            ->once()
            ->andReturnUsing(function (Message $message): Message {
                $message->delivery_status = MessageDeliveryStatus::Queued;
                $message->save();

                return $message->refresh();
            });
        $this->app->instance(WhatsAppOutboundDispatcher::class, $dispatcher);

        $result = app(ConversationFollowUpService::class)->dispatchDue($followUp);

        $this->assertSame(FollowUpStatus::Sent, $result->status);
        $this->assertNotNull($result->sent_message_id);

        $message = Message::query()->findOrFail($result->sent_message_id);
        $this->assertSame(MessageDeliveryStatus::Queued, $message->delivery_status);
        $this->assertNull($message->provider_message_id);
        $this->assertTrue((bool) data_get($message->metadata, 'automated_follow_up'));
    }

    /**
     * @return array{0: User, 1: \App\Domain\Businesses\Models\Business}
     */
    private function memberWithBusiness(string $name = 'Follow Up Shop', string $slug = 'follow-up-shop'): array
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);
        $this->activateChatbot($business);

        return [$user, $business];
    }
}
