<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Suppliers\Models\Supplier;
use App\Models\User;

class SupplierPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $this->belongsToCurrentBusiness($user, $supplier);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $this->belongsToCurrentBusiness($user, $supplier);
    }

    public function deactivate(User $user, Supplier $supplier): bool
    {
        return $this->belongsToCurrentBusiness($user, $supplier);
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

    private function belongsToCurrentBusiness(User $user, Supplier $supplier): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $supplier->business_id === null) {
            return false;
        }

        return (int) $supplier->business_id === (int) $business->id;
    }
}
