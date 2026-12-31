<?php

namespace App\Policies;

use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class ChatbotSettingPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ChatbotManage);
    }

    /**
     * Activate / pause chatbot for the active business (no model instance required).
     */
    public function manage(User $user): bool
    {
        return $this->allows($user, BusinessPermission::ChatbotManage);
    }

    public function view(User $user, ChatbotSetting $setting): bool
    {
        return $this->allowsFor($user, BusinessPermission::ChatbotManage, $setting->business_id);
    }
}
