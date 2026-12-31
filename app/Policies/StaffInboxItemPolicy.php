<?php

namespace App\Policies;

use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class StaffInboxItemPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ConversationsHandle);
    }

    public function view(User $user, StaffInboxItem $item): bool
    {
        return $this->allowsFor($user, BusinessPermission::ConversationsHandle, $item->business_id);
    }
}
