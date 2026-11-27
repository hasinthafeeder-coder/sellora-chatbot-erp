<?php

namespace Tests\Feature\Business;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

class BusinessAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_member_can_access_their_business(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Owned', 'owned');
        $this->attach($user, $business);

        $this->assertTrue($user->can('view', $business));
        $this->assertTrue($user->can('access', $business));
        $this->assertTrue(Gate::forUser($user)->allows('view', $business));
    }

    public function test_unrelated_user_cannot_access_another_business(): void
    {
        $member = User::factory()->create();
        $stranger = User::factory()->create();
        $business = $this->makeBusiness('Private', 'private');
        $this->attach($member, $business);

        $this->assertFalse($stranger->can('view', $business));
        $this->assertFalse($stranger->can('access', $business));
    }

    public function test_inactive_business_cannot_be_accessed_through_business_context(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Inactive Co', 'inactive-co');
        $this->attach($user, $business);

        $business->update(['is_active' => false]);

        $this->assertFalse(app(BusinessContext::class)->userCanAccess($user, $business->fresh()));
        $this->assertFalse($user->can('view', $business->fresh()));

        $this->expectException(AccessDeniedHttpException::class);

        app(BusinessContext::class)->resolve($user, $business->id);
    }

    public function test_unauthenticated_user_cannot_pass_business_policy(): void
    {
        $business = $this->makeBusiness('Solo', 'solo');

        $this->assertFalse(Gate::allows('view', $business));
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
