<?php

namespace App\Policies;

use App\Domain\Orders\Models\Order;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

/**
 * Every role works on orders. Corrections and payment review need orders.correct.
 * AI and customers never reach these abilities (LD-1).
 */
class OrderPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OrdersWork);
    }

    public function view(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersWork, $order->business_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, BusinessPermission::OrdersWork);
    }

    public function confirm(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersWork, $order->business_id);
    }

    public function fulfil(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersWork, $order->business_id);
    }

    public function recordPayment(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersWork, $order->business_id);
    }

    public function recordDelivery(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersWork, $order->business_id);
    }

    public function correctDelivery(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersCorrect, $order->business_id);
    }

    public function resolveQuantity(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersCorrect, $order->business_id);
    }

    public function receiveReturn(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersCorrect, $order->business_id);
    }

    public function reviewPayment(User $user, Order $order): bool
    {
        return $this->allowsFor($user, BusinessPermission::OrdersCorrect, $order->business_id);
    }
}
