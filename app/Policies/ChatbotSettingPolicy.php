<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Models\User;

/**
 * Chatbot settings authorization for the active business context.
 *
 * Role matrices remain unlocked — active membership is the current convention.
 */
class ChatbotSettingPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    /**
     * Activate / pause chatbot for the active business (no model instance required).
     */
    public function manage(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, ChatbotSetting $setting): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && (int) $setting->business_id === (int) $business->id;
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
}
