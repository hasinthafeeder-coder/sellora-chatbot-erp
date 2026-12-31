<?php

namespace App\Policies;

use App\Domain\Expenses\Models\Expense;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class ExpensePolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OperationsManage);
    }

    public function view(User $user, Expense $expense): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $expense->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OperationsManage);
    }

    public function update(User $user, Expense $expense): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $expense->business_id);
    }

    public function deactivate(User $user, Expense $expense): bool
    {
        return $this->allowsFor($user, BusinessPermission::OperationsManage, $expense->business_id);
    }
}
