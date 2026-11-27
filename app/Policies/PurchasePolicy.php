<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Purchases\Models\Purchase;
use App\Models\User;

/**
 * Membership + active business context only.
 * No invented role hierarchy (SELLORA_BUSINESS_RULES_V1 §4 / §32).
 */
class PurchasePolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Purchase $purchase): bool
    {
        return $this->belongsToCurrentBusiness($user, $purchase);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function receive(User $user, Purchase $purchase): bool
    {
        return $this->belongsToCurrentBusiness($user, $purchase);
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

    private function belongsToCurrentBusiness(User $user, Purchase $purchase): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $purchase->business_id === null) {
            return false;
        }

        return (int) $purchase->business_id === (int) $business->id;
    }
}
