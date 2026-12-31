<?php

namespace App\Policies;

use App\Domain\Suppliers\Models\Supplier;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class SupplierPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OperationsManage);
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $supplier->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OperationsManage);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $supplier->business_id);
    }

    public function deactivate(User $user, Supplier $supplier): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $supplier->business_id);
    }
}
