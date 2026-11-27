<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Models\User;

/**
 * Platform connection authorization.
 *
 * Follows existing workspace conventions: any active member of the resolved
 * BusinessContext may manage that business's connections. Role/permission
 * matrices are unlocked (SELLORA_BUSINESS_RULES_V1 §32) and must not be invented.
 */
class PlatformConnectionPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, PlatformConnection $connection): bool
    {
        return $this->belongsToCurrentBusiness($user, $connection);
    }

    public function manage(User $user, PlatformConnection $connection): bool
    {
        return $this->belongsToCurrentBusiness($user, $connection);
    }

    public function disconnect(User $user, PlatformConnection $connection): bool
    {
        return $this->manage($user, $connection);
    }

    public function connect(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    private function hasActiveBusinessContext(User $user): bool
    {
        if (! $this->businessContext->check()) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && $this->businessContext->userCanAccess($user, $business);
    }

    private function belongsToCurrentBusiness(User $user, PlatformConnection $connection): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $connection->business_id === null) {
            return false;
        }

        return (int) $connection->business_id === (int) $business->id;
    }
}
