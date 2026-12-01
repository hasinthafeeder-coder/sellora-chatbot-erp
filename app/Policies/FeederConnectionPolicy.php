<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Models\User;

/**
 * Feeder connection authorization.
 *
 * Active BusinessContext membership is required. Role matrices are unlocked
 * (SELLORA_BUSINESS_RULES_V1) and must not be invented here.
 */
class FeederConnectionPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, FeederConnection $connection): bool
    {
        return $this->belongsToCurrentBusiness($user, $connection);
    }

    public function connect(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function revoke(User $user, FeederConnection $connection): bool
    {
        return $this->belongsToCurrentBusiness($user, $connection);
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

    private function belongsToCurrentBusiness(User $user, FeederConnection $connection): bool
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
