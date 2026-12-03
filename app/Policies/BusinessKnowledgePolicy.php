<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Models\User;

/**
 * Business knowledge authorization for the active business context.
 *
 * Role matrices remain unlocked — active membership is the current convention.
 */
class BusinessKnowledgePolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function manage(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    /**
     * Explicit approval of completed business knowledge for chatbot activation.
     * Role matrices remain unlocked — any active business member may approve.
     */
    public function approve(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, BusinessKnowledge $knowledge): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && (int) $knowledge->business_id === (int) $business->id;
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
