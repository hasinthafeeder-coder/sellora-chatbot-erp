<?php

namespace App\Policies;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class ConversationPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ConversationsHandle);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ConversationsHandle);
    }

    public function view(User $user, Conversation $conversation): bool
    {
        return $this->allowsFor($user, BusinessPermission::ConversationsHandle, $conversation->business_id);
    }

    public function reply(User $user, Conversation $conversation): bool
    {
        return $this->allowsFor($user, BusinessPermission::ConversationsHandle, $conversation->business_id);
    }

    public function manage(User $user, Conversation $conversation): bool
    {
        return $this->allowsFor($user, BusinessPermission::ConversationsHandle, $conversation->business_id);
    }
}
