<?php

namespace App\Policies;

use App\Domain\Products\Models\Product;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class ProductPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CatalogView);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogView, $product->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CatalogManage);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogManage, $product->business_id);
    }

    public function deactivate(User $user, Product $product): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogManage, $product->business_id);
    }
}
