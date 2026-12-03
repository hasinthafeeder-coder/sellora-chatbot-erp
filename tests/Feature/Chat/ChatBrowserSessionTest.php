<?php

namespace Tests\Feature\Chat;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

/**
 * Browser-oriented chat session tests.
 *
 * These are simulated Laravel feature tests (actingAs / withSession / middleware
 * inspection). They are NOT browser E2E verification.
 */
class ChatBrowserSessionTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_guest_browser_chat_requests_are_rejected(): void
    {
        $this->postJson('/api/chat/conversations')
            ->assertUnauthorized();

        $conversation = Conversation::query()->create([
            'business_id' => $this->makeBusiness('Solo', 'solo')->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->getJson("/api/chat/conversations/{$conversation->id}")
            ->assertUnauthorized();

        $this->postJson("/api/chat/conversations/{$conversation->id}/messages", [
            'message' => 'hello',
        ])->assertUnauthorized();
    }

    public function test_authenticated_session_with_business_context_can_use_chat_flow(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $this->fakeAiProvider('Hello from assistant');

        $create = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson('/api/chat/conversations');

        $create->assertCreated()
            ->assertJsonPath('channel', 'web')
            ->assertJsonPath('status', 'ai_handling');

        $id = $create->json('id');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->getJson("/api/chat/conversations/{$id}")
            ->assertOk()
            ->assertJsonPath('id', $id);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson("/api/chat/conversations/{$id}/messages", [
                'message' => 'black colour eka thiyenawada?',
            ])
            ->assertCreated()
            ->assertJsonPath('role', 'assistant')
            ->assertJsonPath('content', 'Hello from assistant');
    }

    public function test_chat_mutating_routes_include_web_csrf_middleware(): void
    {
        foreach (['POST', 'GET'] as $method) {
            $uri = $method === 'POST'
                ? '/api/chat/conversations'
                : '/api/chat/conversations/1';

            $route = $this->findRoute($method, $uri);
            $middleware = $route->gatherMiddleware();

            $this->assertContains('web', $middleware);
            $this->assertContains('auth', $middleware);
            $this->assertContains('business.context', $middleware);
            $this->assertContains('throttle:chat', $middleware);
        }

        $messageRoute = $this->findRoute('POST', '/api/chat/conversations/1/messages');
        $this->assertContains('web', $messageRoute->gatherMiddleware());
    }

    /**
     * Framework feature tests skip CSRF via PreventRequestForgery::runningUnitTests().
     * This simulates a non-test request so token mismatch is enforced.
     * Not a browser E2E check.
     */
    public function test_state_changing_request_without_csrf_token_is_rejected_when_forgery_checks_run(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $this->actingAs($user);
        $request = Request::create('/api/chat/conversations', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_BUSINESS_ID' => (string) $business->id,
            // Deliberately omit X-CSRF-TOKEN / _token / same-origin Sec-Fetch-Site.
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
        ]);
        $request->setLaravelSession($this->app['session']->driver());
        $request->setUserResolver(fn () => $user);

        $middleware = new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };

        $this->expectException(TokenMismatchException::class);

        $middleware->handle($request, fn () => response()->json(['ok' => true]));
    }

    public function test_inactive_membership_is_rejected(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Business A', 'business-a');

        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => self::TEST_ROLE,
            'is_active' => false,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson('/api/chat/conversations')
            ->assertForbidden();
    }

    public function test_inactive_business_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $business->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson('/api/chat/conversations')
            ->assertForbidden();
    }

    public function test_cross_business_conversation_access_is_rejected(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $conversationB = Conversation::query()->create([
            'business_id' => $businessB->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->fakeAiProvider();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->withHeaders($this->browserHeaders($businessA))
            ->getJson("/api/chat/conversations/{$conversationB->id}")
            ->assertForbidden();

        $this->actingAs($userA)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->withHeaders($this->browserHeaders($businessA))
            ->postJson("/api/chat/conversations/{$conversationB->id}/messages", [
                'message' => 'cross tenant write',
            ])
            ->assertForbidden();
    }

    public function test_chat_throttling_remains_effective_on_web_stack(): void
    {
        config(['ai.chat_rate_limit_per_minute' => 3]);

        [$user, $business] = $this->memberWithBusiness();
        RateLimiter::clear('chat:'.$user->id);

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)
                ->withSession([BusinessContext::SESSION_KEY => $business->id])
                ->withHeaders($this->browserHeaders($business))
                ->postJson('/api/chat/conversations')
                ->assertCreated();
        }

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson('/api/chat/conversations')
            ->assertStatus(429);
    }

    public function test_validation_remains_effective_on_web_stack(): void
    {
        [$user, $business] = $this->memberWithBusiness();
        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson("/api/chat/conversations/{$conversation->id}/messages", [
                'message' => '   ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['message']);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders($this->browserHeaders($business))
            ->postJson('/api/chat/conversations', [
                'business_id' => $business->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['business_id']);
    }

    public function test_session_business_context_alone_is_sufficient_when_verified(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->withHeaders([
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ])
            ->postJson('/api/chat/conversations')
            ->assertCreated()
            ->assertJsonPath('status', 'ai_handling');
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

    /**
     * Headers the Conversations Blade UI sends (credentials: same-origin).
     *
     * @return array<string, string>
     */
    private function browserHeaders(Business $business): array
    {
        return [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
            BusinessContext::HEADER_NAME => (string) $business->id,
        ];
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

    private function findRoute(string $method, string $uri): Route
    {
        $route = app('router')->getRoutes()->match(
            Request::create($uri, $method)
        );

        $this->assertInstanceOf(Route::class, $route);

        return $route;
    }
}
