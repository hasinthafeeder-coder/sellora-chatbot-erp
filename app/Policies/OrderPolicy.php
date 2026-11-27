<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Models\Order;
use App\Models\User;

/**
 * Membership + active business context only.
 * No invented role hierarchy (SELLORA_BUSINESS_RULES_V1 §4 / §32).
 */
class OrderPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    public function create(User $user): bool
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

    private function belongsToCurrentBusiness(User $user, Order $order): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $order->business_id === null) {
            return false;
        }

        return (int) $order->business_id === (int) $business->id;
    }
}
