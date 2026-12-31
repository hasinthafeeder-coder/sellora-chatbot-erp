<?php

namespace App\Policies;

use App\Domain\Customers\Models\Customer;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class CustomerPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CustomersManage);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->allowsFor($user, BusinessPermission::CustomersManage, $customer->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::CustomersManage);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->allowsFor($user, BusinessPermission::CustomersManage, $customer->business_id);
    }

    public function deactivate(User $user, Customer $customer): bool
    {
        return $this->allowsFor($user, BusinessPermission::CustomersDeactivate, $customer->business_id);
    }
}
