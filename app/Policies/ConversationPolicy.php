<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Conversations\Models\Conversation;
use App\Models\User;

class ConversationPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    /**
     * List conversations in the currently resolved business context.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    /**
     * Start a conversation in the currently resolved business context.
     */
    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    /**
     * View a conversation and its messages.
     */
    public function view(User $user, Conversation $conversation): bool
    {
        return $this->belongsToCurrentBusiness($user, $conversation);
    }

    /**
     * Post a customer message into a conversation.
     */
    public function reply(User $user, Conversation $conversation): bool
    {
        return $this->belongsToCurrentBusiness($user, $conversation);
    }

    /**
     * Agent workflow: claim, takeover, notes, resolve, resume AI.
     */
    public function manage(User $user, Conversation $conversation): bool
    {
        return $this->belongsToCurrentBusiness($user, $conversation);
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

    private function belongsToCurrentBusiness(User $user, Conversation $conversation): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $conversation->business_id === null) {
            return false;
        }

        return (int) $conversation->business_id === (int) $business->id;
    }
}
