<?php

namespace Tests\Feature\Team;

use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MembershipRoleMigrationTest extends TestCase
{
    use CreatesTeams;
    use RefreshDatabase;

    public function test_the_billing_owner_becomes_owner_and_everyone_else_agent(): void
    {
        $business = $this->makeBusiness();
        $first = $this->addMember($business, 'member');
        $billing = $this->addMember($business, 'member');
        $this->setBillingOwner($business, $billing);

        $this->migration()->up();

        $this->assertSame('agent', $this->membershipOf($first, $business)->role);
        $this->assertSame('owner', $this->membershipOf($billing, $business)->role);
    }

    public function test_the_earliest_active_member_is_the_fallback_per_business(): void
    {
        $businessA = $this->makeBusiness('shop-a');
        $businessB = $this->makeBusiness('shop-b');
        $removed = $this->addMember($businessA, 'member');
        $this->membershipOf($removed, $businessA)->update(['is_active' => false]);
        $firstActive = $this->addMember($businessA, 'member');
        $second = $this->addMember($businessA, 'member');
        $onlyB = $this->addMember($businessB, 'member');
        // The billing owner of A is a member of B only, so A uses its fallback.
        $this->setBillingOwner($businessA, $onlyB);

        $this->migration()->up();

        $this->assertSame('agent', $this->membershipOf($removed, $businessA)->role);
        $this->assertFalse((bool) $this->membershipOf($removed, $businessA)->is_active);
        $this->assertSame('owner', $this->membershipOf($firstActive, $businessA)->role);
        $this->assertSame('agent', $this->membershipOf($second, $businessA)->role);
        $this->assertSame('owner', $this->membershipOf($onlyB, $businessB)->role);
    }

    public function test_an_existing_owner_is_kept_and_down_restores_the_placeholder(): void
    {
        $business = $this->makeBusiness();
        $member = $this->addMember($business, 'member');
        $owner = $this->addMember($business, 'owner');

        $this->migration()->up();
        $this->assertSame('agent', $this->membershipOf($member, $business)->role);
        $this->assertSame('owner', $this->membershipOf($owner, $business)->role);

        $this->migration()->down();
        $this->assertSame('member', $this->membershipOf($member, $business)->role);
        $this->assertSame('member', $this->membershipOf($owner, $business)->role);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_30_000003_assign_business_membership_roles.php');
    }

    private function setBillingOwner(Business $business, User $user): void
    {
        $business->billing_owner_id = app(BillingOwnerService::class)->resolveOrCreateForUser($user)->id;
        $business->save();
    }
}
