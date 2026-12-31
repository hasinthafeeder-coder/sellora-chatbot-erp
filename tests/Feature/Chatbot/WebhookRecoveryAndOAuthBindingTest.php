<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Attribution\Services\MetaPageLeadService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingInboundProcessor;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookIngestService;
use App\Domain\Chatbot\Integrations\Services\OAuthStateService;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppInboundProcessor;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 0A fixes F (failed platform webhook recovery) and H (OAuth callback binding).
 */
class WebhookRecoveryAndOAuthBindingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.oauth_redirect_uri' => 'https://sellora.test/integrations/meta/oauth/callback',
            'meta.graph_version' => 'v21.0',
            'meta.oauth_live_enabled' => true,
            'meta.messenger_oauth_enabled' => true,
            'meta.instagram_oauth_enabled' => true,
        ]);
    }

    public function test_generic_processing_failure_is_marked_failed_and_rethrown_for_queue_retry(): void
    {
        config(['meta.whatsapp.inbound_ai_job_max_tries' => 5]);
        $this->connectStatusEventAccount();
        $event = $this->statusWebhookEvent();
        $this->failingWhatsAppProcessor();

        try {
            $this->runJob($event);
            $this->fail('Non-final attempt must rethrow so the queue retries.');
        } catch (RuntimeException $e) {
            $this->assertSame('database unavailable', $e->getMessage());
        }

        $event->refresh();
        $this->assertSame('failed', $event->status);
        $this->assertNull($event->processed_at);
        $this->assertSame('database unavailable', $event->error_message);
    }

    public function test_final_attempt_failure_is_terminal_without_rethrow(): void
    {
        config(['meta.whatsapp.inbound_ai_job_max_tries' => 1]);
        $this->connectStatusEventAccount();
        $event = $this->statusWebhookEvent();
        $this->failingWhatsAppProcessor();

        $this->runJob($event);

        $event->refresh();
        $this->assertSame('failed', $event->status);
        $this->assertNotNull($event->processed_at);
    }

    public function test_retry_command_redispatches_settled_failed_events_only(): void
    {
        Queue::fake();

        $failed = $this->statusWebhookEvent(status: 'failed');
        $recentFailure = $this->statusWebhookEvent(status: 'failed');
        $processed = $this->statusWebhookEvent(status: 'processed');
        $stuck = $this->statusWebhookEvent(status: 'accepted');

        DB::table('platform_webhook_events')->whereIn('id', [$failed->id, $processed->id, $stuck->id])->update([
            'updated_at' => now()->subMinutes(30),
            'received_at' => now()->subHour(),
        ]);
        DB::table('platform_webhook_events')->where('id', $recentFailure->id)->update([
            'updated_at' => now()->subMinute(),
            'received_at' => now()->subHour(),
        ]);

        $this->artisan('sellora:retry-failed-platform-webhooks', ['--dry-run' => true])
            ->expectsOutputToContain('2 webhook event(s) match.')
            ->assertSuccessful();
        Queue::assertNothingPushed();
        $this->assertSame('failed', $failed->refresh()->status);

        $this->artisan('sellora:retry-failed-platform-webhooks')
            ->expectsOutputToContain('Re-dispatched 2 webhook event(s).')
            ->assertSuccessful();

        Queue::assertPushed(ProcessPlatformWebhookEvent::class, 2);
        Queue::assertPushed(ProcessPlatformWebhookEvent::class, fn ($job) => $job->webhookEventId === $failed->id);
        Queue::assertPushed(ProcessPlatformWebhookEvent::class, fn ($job) => $job->webhookEventId === $stuck->id);
        $this->assertSame('accepted', $failed->refresh()->status);
        $this->assertSame('failed', $recentFailure->refresh()->status);
        $this->assertSame('processed', $processed->refresh()->status);
    }

    public function test_retry_command_is_not_auto_scheduled(): void
    {
        $this->artisan('schedule:list')
            ->doesntExpectOutputToContain('sellora:retry-failed-platform-webhooks')
            ->assertSuccessful();
    }

    public function test_oauth_state_rejects_other_user_without_consuming(): void
    {
        [$owner, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $intruder = User::factory()->create();
        $states = app(OAuthStateService::class);
        $state = $states->issue($business, $owner, PlatformIdentifier::FacebookMessenger);

        try {
            $states->consume($state->state, PlatformIdentifier::FacebookMessenger, $intruder->id, $business->id);
            $this->fail('Foreign user must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('different user', $e->getMessage());
        }
        $this->assertNull($state->refresh()->consumed_at);

        // Legitimate user can still complete, exactly once.
        $states->consume($state->state, PlatformIdentifier::FacebookMessenger, $owner->id, $business->id);
        $this->assertNotNull($state->refresh()->consumed_at);

        $this->expectException(InvalidArgumentException::class);
        $states->consume($state->state, PlatformIdentifier::FacebookMessenger, $owner->id, $business->id);
    }

    public function test_oauth_state_rejects_other_business_and_expired_state(): void
    {
        [$user, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        $businessB = $this->addBusinessFor($user, 'Shop B', 'shop-b');
        $states = app(OAuthStateService::class);

        $stateB = $states->issue($businessB, $user, PlatformIdentifier::FacebookMessenger);
        try {
            $states->consume($stateB->state, PlatformIdentifier::FacebookMessenger, $user->id, $businessA->id);
            $this->fail('Business mismatch must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('different business', $e->getMessage());
        }
        $this->assertNull($stateB->refresh()->consumed_at);

        $expired = $states->issue($businessA, $user, PlatformIdentifier::FacebookMessenger);
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->expectExceptionMessage('expired');
        $states->consume($expired->state, PlatformIdentifier::FacebookMessenger, $user->id, $businessA->id);
    }

    public function test_callback_with_state_from_other_user_is_rejected_and_creates_nothing(): void
    {
        [$owner, $business] = $this->memberWithBusiness('Shop A', 'shop-a');
        $colleague = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $colleague, 'owner');
        $state = app(OAuthStateService::class)->issue($business, $owner, PlatformIdentifier::FacebookMessenger);

        Http::fake();

        $this->actingAs($colleague)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('integrations.meta.oauth.callback', ['state' => $state->state, 'code' => 'code-x']))
            ->assertRedirect()
            ->assertSessionHasErrors('oauth');

        Http::assertNothingSent();
        $this->assertNull($state->refresh()->consumed_at);
        $this->assertSame(0, PlatformConnection::query()->count());
    }

    public function test_callback_from_a_different_active_business_is_rejected(): void
    {
        [$user, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        $businessB = $this->addBusinessFor($user, 'Shop B', 'shop-b');
        $state = app(OAuthStateService::class)->issue($businessB, $user, PlatformIdentifier::FacebookMessenger);

        Http::fake();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->get(route('integrations.meta.oauth.callback', ['state' => $state->state, 'code' => 'code-y']))
            ->assertRedirect()
            ->assertSessionHasErrors('oauth');

        Http::assertNothingSent();
        $this->assertNull($state->refresh()->consumed_at);
        $this->assertSame(0, PlatformConnection::query()->count());
    }

    private function runJob(PlatformWebhookEvent $event): void
    {
        (new ProcessPlatformWebhookEvent($event->id))->handle(
            app(MetaWebhookIngestService::class),
            app(WhatsAppInboundProcessor::class),
            app(MetaPageMessagingInboundProcessor::class),
            app(MetaPageLeadService::class),
        );
    }

    private function failingWhatsAppProcessor(): void
    {
        $this->mock(WhatsAppInboundProcessor::class, function ($mock): void {
            $mock->shouldReceive('processStatusesOnly')->andThrow(new RuntimeException('database unavailable'));
        });
    }

    /**
     * Statuses are only processed for a known account, so give 'phone-1' an owner.
     */
    private function connectStatusEventAccount(): void
    {
        [, $business] = $this->memberWithBusiness('Status Shop', 'status-shop');

        app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-1',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'token', 'phone_number_id' => 'phone-1'],
        ]);
    }

    private function statusWebhookEvent(string $status = 'accepted'): PlatformWebhookEvent
    {
        return PlatformWebhookEvent::query()->create([
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'platform_connection_id' => null,
            'business_id' => null,
            'dedupe_key' => 'whatsapp_business:'.uniqid('evt_', true),
            'status' => $status,
            'payload' => [
                'object' => 'whatsapp_business_account',
                'entry' => [[
                    'id' => 'waba-1',
                    'changes' => [[
                        'field' => 'messages',
                        'value' => [
                            'metadata' => ['phone_number_id' => 'phone-1'],
                            'statuses' => [['id' => 'wamid.status-1', 'status' => 'delivered', 'timestamp' => (string) time()]],
                        ],
                    ]],
                ]],
            ],
            'received_at' => now(),
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => $name, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        return [$user, $business];
    }

    private function addBusinessFor(User $user, string $name, string $slug): Business
    {
        $business = app(BusinessService::class)->create(['name' => $name, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        return $business;
    }
}
