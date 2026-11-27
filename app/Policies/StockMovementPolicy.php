<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;

/**
 * Inventory authorization uses active business membership via BusinessContext.
 * Does not invent staff roles or permission matrices.
 */
class StockMovementPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, StockMovement $movement): bool
    {
        return $this->movementBelongsToCurrentBusiness($user, $movement);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function update(User $user, StockMovement $movement): bool
    {
        return false;
    }

    public function delete(User $user, StockMovement $movement): bool
    {
        return false;
    }

    public function viewVariant(User $user, ProductVariant $variant): bool
    {
        return $this->variantBelongsToCurrentBusiness($user, $variant);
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

    private function movementBelongsToCurrentBusiness(User $user, StockMovement $movement): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && (int) $movement->business_id === (int) $business->id;
    }

    private function variantBelongsToCurrentBusiness(User $user, ProductVariant $variant): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();
        $variant->loadMissing('product');

        return $business !== null
            && $variant->product !== null
            && (int) $variant->product->business_id === (int) $business->id;
    }
}
