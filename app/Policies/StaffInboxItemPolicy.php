<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Models\User;

/**
 * Read-only staff inbox access: active membership + business context only.
 * No invented role hierarchy (SELLORA_BUSINESS_RULES_V1 §4 / §32).
 */
class StaffInboxItemPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        if (! $this->businessContext->check()) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && $this->businessContext->userCanAccess($user, $business);
    }

    public function view(User $user, StaffInboxItem $item): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        return (int) $item->business_id === (int) $this->businessContext->business()->id;
    }
}
