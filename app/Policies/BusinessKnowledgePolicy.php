<?php

namespace App\Policies;

use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

/**
 * Knowledge includes the bank details customers pay into, so only the owner changes
 * or approves it.
 */
class BusinessKnowledgePolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::KnowledgeView);
    }

    public function view(User $user, BusinessKnowledge $knowledge): bool
    {
        return $this->allowsFor($user, BusinessPermission::KnowledgeView, $knowledge->business_id);
    }

    public function manage(User $user): bool
    {
        return $this->allows($user, BusinessPermission::KnowledgeManage);
    }

    /**
     * Explicit approval of completed business knowledge for chatbot activation.
     */
    public function approve(User $user): bool
    {
        return $this->allows($user, BusinessPermission::KnowledgeManage);
    }
}
