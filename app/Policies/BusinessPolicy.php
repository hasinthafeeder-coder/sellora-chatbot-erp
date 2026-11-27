<?php

namespace App\Policies;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Models\User;

class BusinessPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    /**
     * Determine whether the user may access the given business.
     *
     * Access requires an active business and an active membership.
     * Role/permission matrices are deferred until locked role values are in-repo.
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
     * Any active member of the active business may update its display name.
     *
     * The business must match the resolved BusinessContext — client-selected
     * business IDs are never treated as authorization. Role matrices are deferred.
     */
    public function update(User $user, Business $business): bool
    {
        if (! $this->businessContext->check()) {
            return false;
        }

        $active = $this->businessContext->business();

        if ($active === null || (int) $active->id !== (int) $business->id) {
            return false;
        }

        return $this->businessContext->userCanAccess($user, $business);
    }
}
