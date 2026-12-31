<?php

namespace App\Domain\Users\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\Users\Enums\BusinessRole;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Changes to existing team members. Callers authorize first (team.manage).
 *
 * The owner can be neither changed nor removed: ownership transfer is not supported.
 */
class TeamMemberService
{
    public function __construct(
        private readonly BusinessService $businesses,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    /**
     * @return Collection<int, BusinessMembership>
     */
    public function activeForBusiness(Business $business): Collection
    {
        return BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->with('user:id,name,email')
            ->orderBy('id')
            ->get();
    }

    public function changeRole(Business $business, int $membershipId, BusinessRole $role, User $actor): void
    {
        if (! in_array($role, BusinessRole::assignable(), true)) {
            throw new InvalidArgumentException('Choose the manager or agent role.');
        }

        [$membership, $previousRole] = DB::transaction(function () use ($business, $membershipId, $role): array {
            $membership = $this->lockEditableMember($business, $membershipId);
            $previousRole = $membership->role;
            $membership->update(['role' => $role->value]);

            return [$membership, $previousRole];
        });

        $this->securityAudit->record('team.member_role_changed', $actor, $business, [
            'member_user_id' => $membership->user_id,
            'from_role' => $previousRole,
            'to_role' => $role->value,
        ]);
    }

    /**
     * Deactivates the membership. Access ends on the member's next request, and past
     * orders, messages and audit events keep their author.
     */
    public function remove(Business $business, int $membershipId, User $actor): void
    {
        $membership = DB::transaction(function () use ($business, $membershipId): BusinessMembership {
            $membership = $this->lockEditableMember($business, $membershipId);
            $membership->update(['is_active' => false]);

            return $membership;
        });

        $this->securityAudit->record('team.member_removed', $actor, $business, [
            'member_user_id' => $membership->user_id,
            'role' => $membership->role,
        ]);
    }

    private function lockEditableMember(Business $business, int $membershipId): BusinessMembership
    {
        $this->businesses->lockForUpdate($business);

        $membership = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->findOrFail($membershipId);

        if ($membership->businessRole() === BusinessRole::Owner) {
            throw new InvalidArgumentException('The owner cannot be changed or removed.');
        }

        return $membership;
    }
}
