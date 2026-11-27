<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Category;
use App\Models\User;

class CategoryPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Category $category): bool
    {
        return $this->belongsToCurrentBusiness($user, $category);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function update(User $user, Category $category): bool
    {
        return $this->belongsToCurrentBusiness($user, $category);
    }

    public function deactivate(User $user, Category $category): bool
    {
        return $this->belongsToCurrentBusiness($user, $category);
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

    private function belongsToCurrentBusiness(User $user, Category $category): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $category->business_id === null) {
            return false;
        }

        return (int) $category->business_id === (int) $business->id;
    }
}
