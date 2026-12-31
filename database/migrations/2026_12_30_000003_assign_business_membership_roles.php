<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * T6: replaces the placeholder role `member` with real roles. Deletes nothing.
 *
 * Per business without an owner: the billing owner becomes `owner`, or the earliest
 * active member when the billing owner is not one. Every other `member` becomes `agent`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('business_memberships')
            ->where('role', 'member')
            ->distinct()
            ->orderBy('business_id')
            ->pluck('business_id')
            ->each(function (int|string $businessId): void {
                $hasOwner = DB::table('business_memberships')
                    ->where('business_id', $businessId)
                    ->where('role', 'owner')
                    ->exists();

                if (! $hasOwner) {
                    $ownerMembershipId = $this->ownerMembershipId($businessId);

                    if ($ownerMembershipId !== null) {
                        DB::table('business_memberships')
                            ->where('id', $ownerMembershipId)
                            ->update(['role' => 'owner']);
                    }
                }

                DB::table('business_memberships')
                    ->where('business_id', $businessId)
                    ->where('role', 'member')
                    ->update(['role' => 'agent']);
            });
    }

    public function down(): void
    {
        DB::table('business_memberships')
            ->whereIn('role', ['owner', 'manager', 'agent'])
            ->update(['role' => 'member']);
    }

    private function ownerMembershipId(int|string $businessId): int|string|null
    {
        $activeMembers = fn () => DB::table('business_memberships')
            ->where('business_id', $businessId)
            ->where('role', 'member')
            ->where('is_active', true);

        $billingUserId = DB::table('businesses')
            ->join('billing_owners', 'billing_owners.id', '=', 'businesses.billing_owner_id')
            ->where('businesses.id', $businessId)
            ->value('billing_owners.owner_user_id');

        $billingMembershipId = $billingUserId === null
            ? null
            : $activeMembers()->where('user_id', $billingUserId)->value('id');

        return $billingMembershipId ?? $activeMembers()->orderBy('id')->value('id');
    }
};
