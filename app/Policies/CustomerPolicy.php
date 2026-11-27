<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Customers\Models\Customer;
use App\Models\User;

class CustomerPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->belongsToCurrentBusiness($user, $customer);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->belongsToCurrentBusiness($user, $customer);
    }

    public function deactivate(User $user, Customer $customer): bool
    {
        return $this->belongsToCurrentBusiness($user, $customer);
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

    private function belongsToCurrentBusiness(User $user, Customer $customer): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $customer->business_id === null) {
            return false;
        }

        return (int) $customer->business_id === (int) $business->id;
    }
}
