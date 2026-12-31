<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Businesses\Models\Business;
use App\Domain\Users\Enums\BusinessRole;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Resolves and authorizes billing ownership separately from business membership.
 */
class BillingOwnerService
{
    public function resolveOrCreateForUser(User $user): BillingOwner
    {
        $existing = BillingOwner::query()
            ->where('owner_user_id', $user->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($user): BillingOwner {
                $locked = BillingOwner::query()
                    ->where('owner_user_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked !== null) {
                    return $locked;
                }

                return BillingOwner::query()->create([
                    'owner_user_id' => $user->id,
                    'metadata' => null,
                ]);
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return BillingOwner::query()
                ->where('owner_user_id', $user->id)
                ->firstOrFail();
        }
    }

    public function resolveForBusiness(Business $business): BillingOwner
    {
        if ($business->billing_owner_id !== null) {
            $owner = BillingOwner::query()->whereKey($business->billing_owner_id)->first();
            if ($owner !== null) {
                return $owner;
            }
        }

        $membership = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->where('role', BusinessRole::Owner->value)
            ->orderBy('id')
            ->first();

        if ($membership === null) {
            throw new InvalidArgumentException('Business has no owner who can pay for it.');
        }

        $owner = $this->resolveOrCreateForUser(
            User::query()->whereKey($membership->user_id)->firstOrFail()
        );

        if ($business->billing_owner_id !== (int) $owner->id) {
            $business->billing_owner_id = $owner->id;
            $business->save();
        }

        return $owner;
    }

    public function attachBusiness(Business $business, BillingOwner $owner): Business
    {
        if ($business->billing_owner_id !== null
            && (int) $business->billing_owner_id !== (int) $owner->id
        ) {
            throw new InvalidArgumentException(
                'Business already belongs to a different billing owner. Ownership transfer is not supported by this path.'
            );
        }

        if ((int) $business->billing_owner_id !== (int) $owner->id) {
            $business->billing_owner_id = $owner->id;
            $business->save();
        }

        return $business->refresh();
    }

    public function userOwns(User $user, BillingOwner $owner): bool
    {
        return (int) $owner->owner_user_id === (int) $user->id;
    }

    public function assertUserOwns(User $user, BillingOwner $owner): void
    {
        if (! $this->userOwns($user, $owner)) {
            throw new AccessDeniedHttpException('Only the billing owner can manage subscription, payment, or shared credits.');
        }
    }

    public function assertUserOwnsBusinessBilling(User $user, Business $business): BillingOwner
    {
        $owner = $this->resolveForBusiness($business);
        $this->assertUserOwns($user, $owner);

        return $owner;
    }

    /**
     * @return Collection<int, Business>
     */
    public function businessesForOwner(BillingOwner $owner): Collection
    {
        return Business::query()
            ->where('billing_owner_id', $owner->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * Lock billing owner row for concurrent credit reservation across businesses.
     */
    public function lockForUpdate(BillingOwner $owner): BillingOwner
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Billing owner write lock requires an open database transaction.');
        }

        return BillingOwner::query()
            ->whereKey($owner->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Restrict a billing query to the shared owner credit/subscription pool.
     *
     * Rows with billing_owner_id set match the owner. Legacy rows (billing_owner_id null)
     * match when business_id belongs to an active business under this owner.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public function applyOwnerPoolScope($query, BillingOwner $owner, string $businessIdColumn = 'business_id'): void
    {
        $businessIds = $this->businessesForOwner($owner)->pluck('id')->all();

        $query->where(function ($q) use ($owner, $businessIds, $businessIdColumn): void {
            $q->where('billing_owner_id', $owner->id);

            if ($businessIds !== []) {
                $q->orWhere(function ($legacy) use ($businessIds, $businessIdColumn): void {
                    $legacy->whereNull('billing_owner_id')
                        ->whereIn($businessIdColumn, $businessIds);
                });
            }
        });
    }
}
