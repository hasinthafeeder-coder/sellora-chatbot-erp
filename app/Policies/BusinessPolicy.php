<?php

namespace App\Policies;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class BusinessPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    /**
     * Determine whether the user may access the given business.
     *
     * Access requires an active business and an active membership, whatever the role.
     */
    public function view(User $user, Business $business): bool
    {
        return $this->businessContext->userCanAccess($user, $business);
    }

    /**
     * Alias for operator-facing "work inside this business" checks.
     */
    public function access(User $user, Business $business): bool
    {
        return $this->view($user, $business);
    }

    /**
     * Business settings: the owner of the active business only.
     *
     * The business must match the resolved BusinessContext — client-selected
     * business IDs are never treated as authorization.
     */
    public function update(User $user, Business $business): bool
    {
        return (int) $this->businessContext->business()?->id === (int) $business->id
            && $this->businessContext->allows($user, BusinessPermission::SettingsManage);
    }
}
