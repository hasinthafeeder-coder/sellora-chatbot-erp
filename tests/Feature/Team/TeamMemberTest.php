<?php

namespace Tests\Feature\Team;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Security\Models\SecurityAuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamMemberTest extends TestCase
{
    use CreatesTeams;
    use RefreshDatabase;

    public function test_the_team_page_lists_only_the_active_business_team(): void
    {
        $businessA = $this->makeBusiness('shop-a');
        $businessB = $this->makeBusiness('shop-b');
        $owner = $this->addMember($businessA, 'owner');
        $agent = $this->addMember($businessA, 'agent');
        $foreign = $this->addMember($businessB, 'owner');

        $this->actingIn($businessA, $owner)->get(route('team.index'))
            ->assertOk()
            ->assertSee($owner->email)
            ->assertSee($agent->email)
            ->assertDontSee($foreign->email);
    }

    public function test_a_role_change_applies_on_the_next_request_and_is_audited(): void
    {
        $business = $this->makeBusiness();
        $owner = $this->addMember($business, 'owner');
        $member = $this->addMember($business, 'agent');

        $this->actingIn($business, $member)->get(route('reports'))->assertForbidden();

        $this->actingIn($business, $owner)
            ->put(route('team.members.update', $this->membershipOf($member, $business)->id), ['role' => 'manager'])
            ->assertRedirect(route('team.index'))
            ->assertSessionHasNoErrors();

        $this->actingIn($business, $member)->get(route('reports'))->assertOk();

        $event = SecurityAuditEvent::query()->where('event_type', 'team.member_role_changed')->sole();
        $this->assertSame($business->id, (int) $event->business_id);
        $this->assertSame($owner->id, (int) $event->user_id);
        $this->assertSame('agent', $event->metadata['from_role']);
        $this->assertSame('manager', $event->metadata['to_role']);
    }

    public function test_nobody_can_be_made_owner_or_given_an_unknown_role(): void
    {
        $business = $this->makeBusiness();
        $owner = $this->addMember($business, 'owner');
        $membership = $this->membershipOf($this->addMember($business, 'agent'), $business);

        foreach (['owner', 'member', 'superuser', ''] as $role) {
            $this->actingIn($business, $owner)
                ->put(route('team.members.update', $membership->id), ['role' => $role])
                ->assertSessionHasErrors('role');
        }

        $this->assertSame('agent', $membership->fresh()->role);
    }

    public function test_the_owner_cannot_be_changed_or_removed(): void
    {
        $business = $this->makeBusiness();
        $owner = $this->addMember($business, 'owner');
        $membership = $this->membershipOf($owner, $business);

        $this->actingIn($business, $owner)
            ->put(route('team.members.update', $membership->id), ['role' => 'agent'])
            ->assertSessionHasErrors('team');
        $this->actingIn($business, $owner)
            ->post(route('team.members.remove', $membership->id))
            ->assertSessionHasErrors('team');

        $membership->refresh();
        $this->assertSame('owner', $membership->role);
        $this->assertTrue((bool) $membership->is_active);
    }

    public function test_managers_and_agents_cannot_manage_the_team(): void
    {
        $business = $this->makeBusiness();
        $this->addMember($business, 'owner');
        $target = $this->membershipOf($this->addMember($business, 'agent'), $business);

        foreach (['manager', 'agent'] as $role) {
            $user = $this->addMember($business, $role);
            $own = $this->membershipOf($user, $business);

            $this->actingIn($business, $user)->put(route('team.members.update', $own->id), ['role' => 'manager'])->assertForbidden();
            $this->actingIn($business, $user)->post(route('team.members.remove', $target->id))->assertForbidden();
            $this->assertSame($role, $own->fresh()->role);
        }

        $this->assertTrue((bool) $target->fresh()->is_active);
    }

    public function test_an_owner_cannot_touch_members_of_another_business(): void
    {
        $businessA = $this->makeBusiness('shop-a');
        $businessB = $this->makeBusiness('shop-b');
        $ownerA = $this->addMember($businessA, 'owner');
        $foreign = $this->membershipOf($this->addMember($businessB, 'agent'), $businessB);

        $this->actingIn($businessA, $ownerA)
            ->put(route('team.members.update', $foreign->id), ['role' => 'manager'])
            ->assertNotFound();
        $this->actingIn($businessA, $ownerA)
            ->post(route('team.members.remove', $foreign->id))
            ->assertNotFound();
        // Naming business B does not help either: the owner of A is not a member there.
        $this->actingIn($businessA, $ownerA)
            ->post(route('team.members.remove', $foreign->id), ['business_id' => $businessB->id])
            ->assertForbidden();

        $foreign->refresh();
        $this->assertSame('agent', $foreign->role);
        $this->assertTrue((bool) $foreign->is_active);
    }

    public function test_a_removed_member_loses_access_on_the_next_request_and_the_record_is_kept(): void
    {
        $business = $this->makeBusiness();
        $owner = $this->addMember($business, 'owner');
        $member = $this->addMember($business, 'manager');
        $membership = $this->membershipOf($member, $business);

        $this->actingIn($business, $member)->get(route('orders.index'))->assertOk();

        $this->actingIn($business, $owner)
            ->post(route('team.members.remove', $membership->id))
            ->assertRedirect(route('team.index'));

        $this->assertFalse((bool) $membership->fresh()->is_active);
        $this->actingIn($business, $member)->get(route('orders.index'))->assertForbidden();
        $this->actingIn($business, $member)->get(route('dashboard'))->assertOk()->assertDontSee($business->name);
        $this->assertSame(1, SecurityAuditEvent::query()->where('event_type', 'team.member_removed')->count());
    }

    public function test_after_removal_pages_move_to_the_next_business_but_writes_are_refused(): void
    {
        $businessA = $this->makeBusiness('shop-a');
        $businessB = $this->makeBusiness('shop-b');
        $member = $this->addMember($businessA, 'manager');
        $this->addMember($businessB, 'manager', $member);
        $this->membershipOf($member, $businessA)->update(['is_active' => false]);

        // A form opened for business A must not be saved into business B.
        $this->actingIn($businessA, $member)
            ->post(route('categories.store'), ['name' => 'Meant for A'])
            ->assertForbidden();
        $this->assertDatabaseMissing('categories', ['name' => 'Meant for A']);

        $this->actingIn($businessA, $member)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertSessionHas(BusinessContext::SESSION_KEY, $businessB->id);
    }
}
