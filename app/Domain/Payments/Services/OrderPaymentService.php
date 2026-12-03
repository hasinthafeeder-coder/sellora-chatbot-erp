<?php

namespace App\Domain\Payments\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Enums\OrderLifecycleEventType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderLifecycleEventService;
use App\Domain\Orders\Support\Money;
use App\Domain\Payments\Enums\OrderPaymentMethod;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Enums\OrderPaymentStatus;
use App\Domain\Payments\Exceptions\PaymentException;
use App\Domain\Payments\Models\OrderPayment;
use App\Domain\StaffInbox\Enums\StaffInboxItemType;
use App\Domain\StaffInbox\Services\StaffInboxService;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Order payment lifecycle (Task 32 Decision 9 / spec §7.3).
 *
 * - Payment state is separate from `orders.status`; confirmation never marks paid.
 * - At most one open (pending / under_review) payment record per order.
 * - COD is marked paid only by an authenticated staff member recording collection.
 * - Bank-transfer evidence moves a record to `under_review` — never `paid`.
 *   Only an explicit staff decision marks it `paid`, `rejected` or `insufficient`.
 * - Chatbot / customer claims are never inputs to this service.
 * - Money is DECIMAL(12,2) via {@see Money}; no tax, discount or COGS logic.
 *
 * Q6 (this release): COD collection is allowed once at least one unit has been
 * fulfilled; there is no separate delivery-outcome table.
 */
class OrderPaymentService
{
    public function __construct(
        private readonly StaffInboxService $staffInbox,
        private readonly OrderLifecycleEventService $events,
    ) {}

    /**
     * Create (or return) the single open pending payment for a confirmed order.
     * Returns null when nothing is outstanding.
     */
    public function ensurePendingPayment(Business $business, Order $order): ?OrderPayment
    {
        $this->assertBelongsToBusiness($business, $order);

        return DB::transaction(function () use ($business, $order): ?OrderPayment {
            $locked = $this->lockOrder($business, $order);
            $this->assertConfirmed($locked);

            $payment = $this->ensureOpenPayment($locked, null);
            $this->refreshOrderPaymentStatus($locked);

            return $payment;
        });
    }

    /**
     * Staff records COD cash collection (marks the payment paid).
     *
     * @param  array{amount?: mixed, reference?: ?string, idempotency_key?: ?string}  $input
     */
    public function recordCodCollection(Business $business, Order $order, User $actor, array $input): OrderPayment
    {
        $this->assertBelongsToBusiness($business, $order);

        $amount = $this->parseAmount($input['amount'] ?? null, 'Collection amount');
        $reference = $this->nullableString($input['reference'] ?? null);
        $key = $this->nullableString($input['idempotency_key'] ?? null);

        $replay = $this->findReplay($business, $key, $reference);
        if ($replay !== null) {
            return $this->assertCodReplay($replay, $order, $amount);
        }

        try {
            $paid = DB::transaction(function () use ($business, $order, $actor, $amount, $reference, $key): OrderPayment {
                $locked = $this->lockOrder($business, $order);
                $this->assertConfirmed($locked);

                if ($locked->totalFulfilledQuantity() < 1) {
                    throw new PaymentException('COD can only be collected after at least one item has been fulfilled.');
                }

                $open = $this->ensureOpenPayment($locked, OrderPaymentMethod::Cod);

                if ($open === null) {
                    throw new PaymentException('This order has no outstanding balance.');
                }

                if ($open->status === OrderPaymentStatus::UnderReview) {
                    throw new PaymentException('A payment for this order is under review and must be decided first.');
                }

                $this->assertWithinOutstanding($locked, $amount);

                $open->forceFill([
                    'method' => OrderPaymentMethod::Cod->value,
                    'status' => OrderPaymentStatus::Paid->value,
                    'amount' => $amount,
                    'reference' => $reference,
                    'idempotency_key' => $key,
                    'recorded_by_user_id' => $actor->id,
                    'paid_at' => now(),
                ])->save();

                $this->settle($locked, $open);

                return $open->fresh();
            });

            $this->recordPaymentEvent($business, $order, $paid, $actor);

            return $paid;
        } catch (UniqueConstraintViolationException $exception) {
            $replay = $this->findReplay($business, $key, $reference);
            if ($replay === null) {
                throw $exception;
            }

            return $this->assertCodReplay($replay, $order, $amount);
        }
    }

    /**
     * Staff attaches bank-transfer evidence. The payment becomes `under_review`
     * — evidence is not payment.
     *
     * @param  array{
     *     evidence_path: string,
     *     evidence_original_name?: ?string,
     *     amount?: mixed,
     *     reference?: ?string,
     *     idempotency_key?: ?string,
     * }  $input
     */
    public function submitBankTransferEvidence(Business $business, Order $order, User $actor, array $input): OrderPayment
    {
        $this->assertBelongsToBusiness($business, $order);

        $path = $this->nullableString($input['evidence_path'] ?? null);
        if ($path === null) {
            throw new PaymentException('Payment evidence is required.');
        }

        $name = $this->nullableString($input['evidence_original_name'] ?? null);
        $reference = $this->nullableString($input['reference'] ?? null);
        $key = $this->nullableString($input['idempotency_key'] ?? null);
        $hasAmount = $this->nullableString($input['amount'] ?? null) !== null;
        $amount = $hasAmount ? $this->parseAmount($input['amount'], 'Amount') : null;

        $replay = $this->findReplay($business, $key, $reference);
        if ($replay !== null) {
            return $this->assertBankReplay($replay, $order);
        }

        try {
            return DB::transaction(function () use ($business, $order, $actor, $path, $name, $reference, $key, $amount): OrderPayment {
                $locked = $this->lockOrder($business, $order);
                $this->assertConfirmed($locked);

                $open = $this->ensureOpenPayment($locked, OrderPaymentMethod::BankTransfer);

                if ($open === null) {
                    throw new PaymentException('This order has no outstanding balance.');
                }

                if ($open->status === OrderPaymentStatus::UnderReview) {
                    throw new PaymentException('Payment evidence is already under review for this order.');
                }

                $claimed = $amount ?? Money::of($open->amount, 'Amount');
                $this->assertWithinOutstanding($locked, $claimed);

                $open->forceFill([
                    'method' => OrderPaymentMethod::BankTransfer->value,
                    'status' => OrderPaymentStatus::UnderReview->value,
                    'amount' => $claimed,
                    'reference' => $reference,
                    'idempotency_key' => $key,
                    'evidence_path' => $path,
                    'evidence_original_name' => $name,
                    'recorded_by_user_id' => $actor->id,
                ])->save();

                $this->staffInbox->recordPaymentReview($business, $locked, (int) $open->id, $actor);
                $this->refreshOrderPaymentStatus($locked);

                return $open->fresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $replay = $this->findReplay($business, $key, $reference);
            if ($replay === null) {
                throw $exception;
            }

            return $this->assertBankReplay($replay, $order);
        }
    }

    /**
     * Explicit staff decision on bank-transfer evidence. Authorization is the
     * caller's responsibility (OrderPolicy::reviewPayment).
     */
    public function decideBankTransfer(
        Business $business,
        OrderPayment $payment,
        User $actor,
        OrderPaymentStatus|string $decision,
        ?string $notes = null,
    ): OrderPayment {
        if ((int) $payment->business_id !== (int) $business->id) {
            throw new PaymentException('Payment does not belong to this business.');
        }

        $decision = is_string($decision) ? OrderPaymentStatus::tryFrom($decision) : $decision;

        if (! in_array($decision, [OrderPaymentStatus::Paid, OrderPaymentStatus::Rejected, OrderPaymentStatus::Insufficient], true)) {
            throw new PaymentException('Decision must be paid, rejected or insufficient.');
        }

        $notes = $this->nullableString($notes);

        $decided = false;

        $result = DB::transaction(function () use ($business, $payment, $actor, $decision, $notes, &$decided): OrderPayment {
            $order = Order::query()
                ->where('business_id', $business->id)
                ->whereKey($payment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var OrderPayment $locked */
            $locked = OrderPayment::query()
                ->where('business_id', $business->id)
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === $decision) {
                return $locked; // idempotent replay of the same decision
            }

            if ($locked->method !== OrderPaymentMethod::BankTransfer) {
                throw new PaymentException('Only bank-transfer payments are decided through review.');
            }

            if ($locked->status !== OrderPaymentStatus::UnderReview) {
                throw new PaymentException('Only payments under review can be decided.');
            }

            if ($decision === OrderPaymentStatus::Paid) {
                $this->assertWithinOutstanding($order, Money::of($locked->amount, 'Amount'));
            }

            $locked->forceFill([
                'status' => $decision->value,
                'decided_by_user_id' => $actor->id,
                'decided_at' => now(),
                'decision_notes' => $notes,
                'paid_at' => $decision === OrderPaymentStatus::Paid ? now() : null,
            ])->save();

            $this->staffInbox->resolveForSubject(
                $business,
                StaffInboxItemType::PaymentReview,
                'order_payment',
                (int) $locked->id,
                $actor,
            );

            $this->settle($order, $locked);

            $decided = true;

            return $locked->fresh();
        });

        if ($decided) {
            $order = Order::query()
                ->where('business_id', $business->id)
                ->whereKey($result->order_id)
                ->first();

            if ($order !== null) {
                $this->recordPaymentEvent($business, $order, $result, $actor);
            }
        }

        return $result;
    }

    /**
     * Best-effort lifecycle event after a committed payment outcome. Never
     * affects money state if the insert fails.
     */
    private function recordPaymentEvent(Business $business, Order $order, OrderPayment $payment, User $actor): void
    {
        $fresh = Order::query()
            ->where('business_id', $business->id)
            ->whereKey($order->id)
            ->first() ?? $order;

        $this->events->record(
            $business,
            OrderLifecycleEventType::PaymentStatusChanged,
            $fresh,
            [
                'payment_id' => (int) $payment->id,
                'payment_method' => $payment->method?->value,
                'payment_record_status' => $payment->status->value,
                'order_payment_status' => $fresh->paymentState()->value,
                'amount' => (string) $payment->amount,
            ],
            $actor,
        );
    }

    /**
     * Sum of `paid` payments for the order.
     */
    public function paidAmount(Order $order): string
    {
        $sum = Money::zero();

        OrderPayment::query()
            ->where('business_id', $order->business_id)
            ->where('order_id', $order->id)
            ->where('status', OrderPaymentStatus::Paid->value)
            ->pluck('amount')
            ->each(function ($amount) use (&$sum): void {
                $sum = Money::add($sum, Money::of($amount));
            });

        return $sum;
    }

    /**
     * Order total minus paid payments (never negative).
     */
    public function outstandingAmount(Order $order): string
    {
        $remaining = Money::subtract(Money::of($order->total), $this->paidAmount($order));

        return Money::compare($remaining, Money::zero()) > 0 ? $remaining : Money::zero();
    }

    public function openPayment(Order $order): ?OrderPayment
    {
        return OrderPayment::query()
            ->where('business_id', $order->business_id)
            ->where('order_id', $order->id)
            ->whereIn('status', OrderPaymentStatus::openValues())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Derive the order-level display state from payment records and persist it.
     */
    public function refreshOrderPaymentStatus(Order $order): OrderPaymentState
    {
        $paid = $this->paidAmount($order);
        $total = Money::of($order->total);

        if (Money::compare($paid, Money::zero()) > 0 && Money::compare($paid, $total) >= 0) {
            $state = OrderPaymentState::Paid;
        } elseif ($this->openPayment($order)?->status === OrderPaymentStatus::UnderReview) {
            $state = OrderPaymentState::UnderReview;
        } elseif (Money::compare($paid, Money::zero()) > 0) {
            $state = OrderPaymentState::PartiallyPaid;
        } else {
            $state = OrderPaymentState::Unpaid;
        }

        Order::query()
            ->where('business_id', $order->business_id)
            ->whereKey($order->id)
            ->update(['payment_status' => $state->value]);

        $order->setAttribute('payment_status', $state->value);
        $order->syncOriginalAttribute('payment_status');

        return $state;
    }

    /**
     * After a payment is decided/paid: keep one pending placeholder for any
     * remaining balance, then refresh the order display state.
     */
    private function settle(Order $order, OrderPayment $decided): void
    {
        $this->ensureOpenPayment($order, $decided->method);
        $this->refreshOrderPaymentStatus($order);
    }

    /**
     * Return the open payment, creating a pending one for the outstanding
     * balance when none exists. Caller must hold the order row lock.
     */
    private function ensureOpenPayment(Order $order, ?OrderPaymentMethod $method): ?OrderPayment
    {
        $open = $this->openPayment($order);
        if ($open !== null) {
            return $open;
        }

        $outstanding = $this->outstandingAmount($order);
        if (Money::compare($outstanding, Money::zero()) <= 0) {
            return null;
        }

        return OrderPayment::query()->create([
            'business_id' => $order->business_id,
            'order_id' => $order->id,
            'method' => ($method ?? OrderPaymentMethod::normalize($order->payment_method))->value,
            'status' => OrderPaymentStatus::Pending->value,
            'amount' => $outstanding,
            'currency' => $order->currency ?: 'LKR',
        ]);
    }

    private function assertWithinOutstanding(Order $order, string $amount): void
    {
        if (Money::compare($amount, Money::zero()) <= 0) {
            throw new PaymentException('Amount must be greater than zero.');
        }

        if (Money::compare($amount, $this->outstandingAmount($order)) > 0) {
            throw new PaymentException('Amount exceeds the outstanding balance for this order.');
        }
    }

    private function lockOrder(Business $business, Order $order): Order
    {
        /** @var Order $locked */
        $locked = Order::query()
            ->where('business_id', $business->id)
            ->whereKey($order->id)
            ->lockForUpdate()
            ->with('items')
            ->firstOrFail();

        return $locked;
    }

    private function assertBelongsToBusiness(Business $business, Order $order): void
    {
        if ((int) $order->business_id !== (int) $business->id) {
            throw new PaymentException('Order does not belong to this business.');
        }
    }

    private function assertConfirmed(Order $order): void
    {
        if ($order->status !== OrderStatus::Confirmed) {
            throw new PaymentException('Payments can only be recorded for confirmed orders.');
        }
    }

    private function findReplay(Business $business, ?string $key, ?string $reference): ?OrderPayment
    {
        if ($key === null && $reference === null) {
            return null;
        }

        return OrderPayment::query()
            ->where('business_id', $business->id)
            ->where(function ($query) use ($key, $reference): void {
                if ($key !== null) {
                    $query->orWhere('idempotency_key', $key);
                }
                if ($reference !== null) {
                    $query->orWhere('reference', $reference);
                }
            })
            ->orderBy('id')
            ->first();
    }

    private function assertCodReplay(OrderPayment $existing, Order $order, string $amount): OrderPayment
    {
        if ((int) $existing->order_id === (int) $order->id
            && $existing->method === OrderPaymentMethod::Cod
            && $existing->status === OrderPaymentStatus::Paid
            && Money::compare(Money::of($existing->amount), $amount) === 0
        ) {
            return $existing;
        }

        throw new PaymentException('This payment reference or key was already used for a different payment.');
    }

    private function assertBankReplay(OrderPayment $existing, Order $order): OrderPayment
    {
        if ((int) $existing->order_id === (int) $order->id
            && $existing->method === OrderPaymentMethod::BankTransfer
        ) {
            return $existing;
        }

        throw new PaymentException('This payment reference or key was already used for a different payment.');
    }

    private function parseAmount(mixed $value, string $label): string
    {
        try {
            $amount = Money::of($value, $label);
        } catch (InvalidArgumentException $exception) {
            throw new PaymentException($exception->getMessage(), 0, $exception);
        }

        if (Money::compare($amount, Money::zero()) <= 0) {
            throw new PaymentException("{$label} must be greater than zero.");
        }

        return $amount;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }
}
