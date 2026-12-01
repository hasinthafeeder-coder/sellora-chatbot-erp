<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Models\BusinessFaq;
use App\Domain\Chatbot\Models\BusinessFaqPendingQuestion;
use App\Models\User;

/**
 * FAQ learning authorization for the active business context.
 *
 * Role matrices remain unlocked — active membership is the current convention.
 */
class BusinessFaqPolicy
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

    public function view(User $user, BusinessFaq $faq): bool
    {
        return $this->ownsFaq($user, $faq);
    }

    public function update(User $user, BusinessFaq $faq): bool
    {
        return $this->ownsFaq($user, $faq);
    }

    public function viewPending(User $user, BusinessFaqPendingQuestion $pending): bool
    {
        return $this->ownsPending($user, $pending);
    }

    public function updatePending(User $user, BusinessFaqPendingQuestion $pending): bool
    {
        return $this->ownsPending($user, $pending);
    }

    private function ownsFaq(User $user, BusinessFaq $faq): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && (int) $faq->business_id === (int) $business->id;
    }

    private function ownsPending(User $user, BusinessFaqPendingQuestion $pending): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        return $business !== null
            && (int) $pending->business_id === (int) $business->id;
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
