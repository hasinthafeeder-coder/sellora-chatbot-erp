<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

/**
 * Shared rule for tenant policies: active membership, a role that holds the
 * permission, and a record that belongs to the active business.
 */
abstract class BusinessScopedPolicy
{
    public function __construct(
        private readonly BusinessContext $businessContext,
    ) {}

    protected function allows(User $user, BusinessPermission $permission): bool
    {
        return $this->businessContext->allows($user, $permission);
    }

    protected function allowsFor(User $user, BusinessPermission $permission, int|string|null $recordBusinessId): bool
    {
        return $recordBusinessId !== null
            && $this->allows($user, $permission)
            && (int) $recordBusinessId === (int) $this->businessContext->business()?->id;
    }
}
