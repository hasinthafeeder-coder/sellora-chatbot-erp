<?php

namespace App\Policies;

use App\Domain\Purchases\Models\Purchase;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class PurchasePolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OperationsManage);
    }

    public function view(User $user, Purchase $purchase): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $purchase->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OperationsManage);
    }

    public function receive(User $user, Purchase $purchase): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $purchase->business_id);
    }
}
