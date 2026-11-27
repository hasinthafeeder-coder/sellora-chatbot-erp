<?php

namespace Tests\Feature\Business;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Tests\TestCase;

class BusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth', 'business.context'])
            ->get('/__test/business-context', function (BusinessContext $context) {
                return response()->json([
                    'business_id' => $context->business()?->id,
                    'membership_id' => $context->membership()?->id,
                ]);
            });
    }

    public function test_context_resolves_selected_business_for_multi_business_user(): void
    {
        $userA = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($userA, $businessA);
        $this->attach($userA, $businessB);

        $context = app(BusinessContext::class);

        $resolvedA = $context->resolve($userA, $businessA->id);
        $this->assertTrue($businessA->is($resolvedA));
        $this->assertTrue($context->check());

        $context->clear();

        $resolvedB = $context->resolve($userA, $businessB->id);
        $this->assertTrue($businessB->is($resolvedB));
    }

    public function test_user_cannot_resolve_unrelated_businesses(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $businessC = $this->makeBusiness('Business C', 'business-c');

        $this->attach($userA, $businessA);
        $this->attach($userA, $businessB);
        $this->attach($userB, $businessC);

        $context = app(BusinessContext::class);

        try {
            $context->resolve($userB, $businessA->id);
            $this->fail('Expected access denied for Business A.');
        } catch (AccessDeniedHttpException) {
            $this->assertFalse($context->check());
        }

        try {
            $context->resolve($userB, $businessB->id);
            $this->fail('Expected access denied for Business B.');
        } catch (AccessDeniedHttpException) {
            $this->assertFalse($context->check());
        }

        $this->assertTrue($businessC->is($context->resolve($userB, $businessC->id)));
    }

    public function test_supplying_another_users_business_id_is_denied(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');

        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        // Client-supplied business_id is only a selection hint and must be denied
        // when the authenticated user has no active membership.
        $response = $this->actingAs($userA)->getJson(
            '/__test/business-context?business_id='.$businessB->id
        );

        $response->assertForbidden();
        $this->assertFalse(app(BusinessContext::class)->check());
    }

    public function test_header_business_id_for_unrelated_business_is_denied(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');

        $this->attach($userA, $businessA);
        $this->attach($userB, $businessB);

        $response = $this->actingAs($userA)
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $businessB->id])
            ->getJson('/__test/business-context');

        $response->assertForbidden();
    }

    public function test_middleware_establishes_context_for_member(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Business A', 'business-a');
        $membership = $this->attach($user, $business);

        $response = $this->actingAs($user)
            ->withHeaders([BusinessContext::HEADER_NAME => (string) $business->id])
            ->getJson('/__test/business-context');

        $response->assertOk()
            ->assertJsonPath('business_id', $business->id)
            ->assertJsonPath('membership_id', $membership->id);
    }

    public function test_session_active_business_is_used_when_verified(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Business A', 'business-a');
        $this->attach($user, $business);

        $response = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->getJson('/__test/business-context');

        $response->assertOk()
            ->assertJsonPath('business_id', $business->id);
    }

    public function test_unauthenticated_user_cannot_establish_business_context(): void
    {
        $business = $this->makeBusiness('Business A', 'business-a');

        $response = $this->withHeaders([BusinessContext::HEADER_NAME => (string) $business->id])
            ->getJson('/__test/business-context');

        $response->assertUnauthorized();
    }

    public function test_resolve_from_request_rejects_unauthenticated_user(): void
    {
        $this->expectException(UnauthorizedHttpException::class);

        app(BusinessContext::class)->resolveFromRequest(request());
    }

    public function test_activate_persists_verified_business_in_session(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Business A', 'business-a');
        $businessB = $this->makeBusiness('Business B', 'business-b');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);

        $this->actingAs($user);
        $request = request();
        $request->setLaravelSession($this->app['session']->driver());

        app(BusinessContext::class)->activate($user, $businessB->id, $request);

        $this->assertSame($businessB->id, $request->session()->get(BusinessContext::SESSION_KEY));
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
}
