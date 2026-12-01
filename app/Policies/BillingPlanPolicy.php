<?php

namespace App\Policies;

use App\Domain\Billing\Models\BillingPlan;
use App\Models\User;

/**
 * Platform-admin-only billing plan management.
 *
 * Tenant members cannot create plans, change rates, or assign themselves plans.
 */
class BillingPlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function view(User $user, BillingPlan $plan): bool
    {
        return $user->isPlatformAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function update(User $user, BillingPlan $plan): bool
    {
        return $user->isPlatformAdmin();
    }

    public function assign(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function viewUsage(User $user): bool
    {
        return $user->isPlatformAdmin();
    }
}
