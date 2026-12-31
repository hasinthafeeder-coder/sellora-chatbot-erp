<?php

namespace App\Policies;

use App\Domain\Chatbot\Models\BusinessFaq;
use App\Domain\Chatbot\Models\BusinessFaqPendingQuestion;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class BusinessFaqPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ChatbotManage);
    }

    public function manage(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ChatbotManage);
    }

    public function view(User $user, BusinessFaq $faq): bool
    {
        return $this->allowsFor($user, BusinessPermission::ChatbotManage, $faq->business_id);
    }

    public function update(User $user, BusinessFaq $faq): bool
    {
        return $this->allowsFor($user, BusinessPermission::ChatbotManage, $faq->business_id);
    }

    public function viewPending(User $user, BusinessFaqPendingQuestion $pending): bool
    {
        return $this->allowsFor($user, BusinessPermission::ChatbotManage, $pending->business_id);
    }

    public function updatePending(User $user, BusinessFaqPendingQuestion $pending): bool
    {
        return $this->allowsFor($user, BusinessPermission::ChatbotManage, $pending->business_id);
    }
}
