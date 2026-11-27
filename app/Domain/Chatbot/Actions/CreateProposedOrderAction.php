<?php

namespace App\Domain\Chatbot\Actions;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Models\User;

/**
 * Narrow application action: validate + persist a `proposed` order only.
 *
 * The AI never calls this directly. Callers must supply an already-structured
 * proposal array. Confirmation / stock deduction remain blocked (Task 32).
 */
class CreateProposedOrderAction
{
    public function __construct(
        private readonly OrderService $orders,
    ) {}

    /**
     * @param  array<string, mixed>  $proposal
     */
    public function handle(Business $business, array $proposal, ?User $actor = null): Order
    {
        return $this->orders->createProposed($business, $proposal, [
            'user' => $actor,
        ]);
    }
}
