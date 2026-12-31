<?php

namespace App\Policies;

use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

/**
 * Stock movements are an append-only history: nobody edits or deletes them.
 */
class StockMovementPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CatalogView);
    }

    public function view(User $user, StockMovement $movement): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogView, $movement->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CatalogManage);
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
        $variant->loadMissing('product');

        return $this->allowsFor($user, BusinessPermission::CatalogView, $variant->product?->business_id);
    }
}
