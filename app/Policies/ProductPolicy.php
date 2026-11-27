<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->belongsToCurrentBusiness($user, $product);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->belongsToCurrentBusiness($user, $product);
    }

    public function deactivate(User $user, Product $product): bool
    {
        return $this->belongsToCurrentBusiness($user, $product);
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

    private function belongsToCurrentBusiness(User $user, Product $product): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $product->business_id === null) {
            return false;
        }

        return (int) $product->business_id === (int) $business->id;
    }
}
