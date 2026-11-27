<?php

namespace Tests\Feature\Business;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessMembershipTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_user_can_belong_to_a_business(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Alpha');

        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $this->assertTrue(
            $user->businessMemberships()->where('business_id', $business->id)->exists()
        );
        $this->assertTrue($business->users()->where('users.id', $user->id)->exists());
    }

    public function test_same_user_cannot_have_duplicate_membership(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Alpha');
        $service = app(BusinessService::class);

        $service->addMembership($business, $user, self::TEST_ROLE);

        $this->expectException(QueryException::class);

        $service->addMembership($business, $user, self::TEST_ROLE);
    }

    public function test_user_can_belong_to_multiple_businesses(): void
    {
        $user = User::factory()->create();
        $service = app(BusinessService::class);
        $businessA = $this->makeBusiness('Alpha');
        $businessB = $this->makeBusiness('Beta');

        $service->addMembership($businessA, $user, self::TEST_ROLE);
        $service->addMembership($businessB, $user, self::TEST_ROLE);

        $this->assertSame(2, $user->businessMemberships()->count());
        $this->assertSame(2, $user->businesses()->count());
    }

    public function test_inactive_membership_does_not_grant_access(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Alpha');

        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => self::TEST_ROLE,
            'is_active' => false,
        ]);

        $context = app(BusinessContext::class);

        $this->assertFalse($context->userCanAccess($user, $business));
        $this->assertFalse($user->can('view', $business));
    }

    private function makeBusiness(string $name): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => strtolower($name),
        ]);
    }
}
