<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Credits added by a platform admin after checking a payment outside the app.
 * LKR 1 paid = 1 credit. One payment reference can add credits once, for any tenant.
 */
class AdminCreditTopUpService
{
    /** Guard against typing mistakes, not a business limit. */
    public const MAX_AMOUNT = '100000.00';

    public function __construct(
        private readonly CreditAllocationService $allocations,
        private readonly BillingOwnerService $billingOwners,
        private readonly SecurityAuditLogger $audit,
    ) {}

    public function topUp(
        Business $business,
        string $amount,
        string $paymentReference,
        User $admin,
        ?string $note = null,
    ): BillingCreditAllocation {
        if (! $admin->isPlatformAdmin()) {
            throw new BillingException('Only a platform admin can add credits.');
        }

        $amount = Money::of($amount, 'Top-up amount');
        if (Money::compare($amount, Money::zero()) <= 0 || Money::compare($amount, self::MAX_AMOUNT) > 0) {
            throw new BillingException('The top-up amount must be above 0 and at most LKR '.self::MAX_AMOUNT.'.');
        }

        $reference = self::normalizeReference($paymentReference);
        if ($reference === '') {
            throw new BillingException('A payment reference is required.');
        }

        try {
            $this->billingOwners->resolveForBusiness($business);
        } catch (InvalidArgumentException) {
            throw new BillingException('This business has no member yet, so it has no billing owner to receive credits.');
        }

        $referenceHash = hash('sha256', $reference);

        try {
            // The database only blocks duplicates inside one business; this covers all of them.
            $allocation = self::referenceLock($reference)->block(
                10,
                function () use ($business, $amount, $reference, $referenceHash, $admin, $note): BillingCreditAllocation {
                    if ($this->referenceUsed($reference)) {
                        throw new BillingException('This payment reference was already used to add credits.');
                    }

                    if (SubscriptionEnquiry::query()->whereRaw('upper(payment_reference) = ?', [$reference])->exists()) {
                        throw new BillingException('This payment reference was already used for a subscription payment.');
                    }

                    return $this->allocations->allocatePurchasedCredits(
                        business: $business,
                        amount: $amount,
                        verifiedPaymentReference: $reference,
                        idempotencyKey: 'admin-top-up:'.$referenceHash,
                        actor: $admin,
                        reason: $note !== null && trim($note) !== '' ? trim($note) : 'Admin top-up after verified payment',
                    );
                },
            );
        } catch (LockTimeoutException) {
            throw new BillingException('Another top-up with this payment reference is being saved. Try again.');
        }

        $this->audit->record(
            'billing.admin_credit_top_up',
            user: $admin,
            business: $business,
            metadata: [
                'allocation_id' => (int) $allocation->id,
                'amount_lkr' => $amount,
                'payment_reference' => $reference,
            ],
        );

        return $allocation;
    }

    /**
     * @return Collection<int, BillingCreditAllocation>
     */
    public function recentFor(Business $business, int $limit = 10): Collection
    {
        return BillingCreditAllocation::query()
            ->where('business_id', $business->id)
            ->where('source', CreditAllocationSource::Purchased->value)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public static function normalizeReference(string $reference): string
    {
        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $reference)));
    }

    /**
     * Shared by every flow that accepts a bank reference, so one transfer is used once.
     */
    public static function referenceLock(string $normalizedReference): Lock
    {
        return Cache::lock('billing.admin-top-up.'.hash('sha256', $normalizedReference), 30);
    }

    private function referenceUsed(string $reference): bool
    {
        return BillingCreditAllocation::query()
            ->where('source', CreditAllocationSource::Purchased->value)
            ->whereRaw('upper(purchase_reference) = ?', [$reference])
            ->exists();
    }
}
