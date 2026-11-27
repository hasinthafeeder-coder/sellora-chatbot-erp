<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Expenses\Models\Expense;
use App\Models\User;

class ExpensePolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Expense $expense): bool
    {
        return $this->belongsToCurrentBusiness($user, $expense);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function update(User $user, Expense $expense): bool
    {
        return $this->belongsToCurrentBusiness($user, $expense);
    }

    public function deactivate(User $user, Expense $expense): bool
    {
        return $this->belongsToCurrentBusiness($user, $expense);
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

    private function belongsToCurrentBusiness(User $user, Expense $expense): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $expense->business_id === null) {
            return false;
        }

        return (int) $expense->business_id === (int) $business->id;
    }
}
