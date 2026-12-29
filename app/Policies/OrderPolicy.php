<?php

namespace App\Policies;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Models\Order;
use App\Models\User;

/**
 * Membership + active business context only.
 * No invented role hierarchy (SELLORA_BUSINESS_RULES_V1 §4 / §32).
 */
class OrderPolicy
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    public function view(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    public function create(User $user): bool
    {
        return $this->hasActiveBusinessContext($user);
    }

    /**
     * Staff confirmation of draft/proposed orders (Task 32 / LD-1).
     * Active membership + business context only — no invented role matrix.
     */
    public function confirm(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    /**
     * Staff fulfilment of confirmed orders (Task 32 Decision 7).
     * Same membership + business-context rule as confirm.
     */
    public function fulfil(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    /**
     * Staff recording COD collection / bank evidence (Task 32 Decision 9).
     * Authenticated business member only — never the chatbot or customer.
     */
    public function recordPayment(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    /**
     * Record a delivery outcome (LD-12). Same boundary as fulfilment; no new role.
     */
    public function recordDelivery(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    /**
     * Void or re-deliver an earlier delivery outcome. Same boundary as
     * recording delivery; no new role.
     */
    public function correctDelivery(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    /**
     * Resolve never-issued quantity as terminal for delivery (LD-5). Same
     * boundary as fulfilment; no new role.
     */
    public function resolveQuantity(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
    }

    /**
     * Staff decision on bank-transfer evidence (paid / rejected / insufficient)
     * and viewing private evidence.
     */
    public function reviewPayment(User $user, Order $order): bool
    {
        return $this->belongsToCurrentBusiness($user, $order);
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

    private function belongsToCurrentBusiness(User $user, Order $order): bool
    {
        if (! $this->hasActiveBusinessContext($user)) {
            return false;
        }

        $business = $this->businessContext->business();

        if ($business === null || $order->business_id === null) {
            return false;
        }

        return (int) $order->business_id === (int) $business->id;
    }
}
