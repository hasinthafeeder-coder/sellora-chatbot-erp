<?php

namespace App\Policies;

use App\Domain\Products\Models\Category;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class CategoryPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CatalogView);
    }

    public function view(User $user, Category $category): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogView, $category->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CatalogManage);
    }

    public function update(User $user, Category $category): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogManage, $category->business_id);
    }

    public function deactivate(User $user, Category $category): bool
    {
        return $this->allowsFor($user, BusinessPermission::CatalogManage, $category->business_id);
    }
}
