<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\CreditAllocationSource;
use App\Domain\Billing\Enums\CreditLedgerEntryType;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingCreditLedgerEntry;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreditAllocationService
{
    public function __construct(
        private readonly BillingOwnerService $billingOwners,
    ) {}

    public function allocateWelcomeCreditsOnce(Business $business, ?User $actor = null): BillingCreditAllocation
    {
        $amount = Money::of(
            (string) config('sellora.billing.welcome_credit_amount', '2000.00'),
            'Welcome credit amount'
        );

        return $this->allocate(
            business: $business,
            source: CreditAllocationSource::Welcome,
            amount: $amount,
            idempotencyKey: 'welcome:'.$business->id,
            actor: $actor,
            reason: 'One-time promotional welcome AI credits',
            purchaseReference: null,
        );
    }

    /**
     * Credits included with one paid renewal period. Repeated calls for the same period
     * return the first grant. Null when renewal credits are configured as zero.
     */
    public function allocateRenewalCreditsOnce(
        Business $business,
        BillingSubscription $renewal,
        ?User $actor = null,
    ): ?BillingCreditAllocation {
        $amount = Money::of(
            (string) config('sellora.billing.renewal_credit_amount', '1500.00'),
            'Renewal credit amount'
        );
        if (Money::compare($amount, Money::zero()) === 0) {
            return null;
        }

        return $this->allocate(
            business: $business,
            source: CreditAllocationSource::Renewal,
            amount: $amount,
            idempotencyKey: 'renewal:'.$renewal->id,
            actor: $actor,
            reason: 'AI credits included with paid subscription renewal',
            purchaseReference: null,
        );
    }

    /**
     * Purchased prepaid credits — only after a verified payment reference exists.
     * Does not invent payment gateway success.
     */
    public function allocatePurchasedCredits(
        Business $business,
        string $amount,
        string $verifiedPaymentReference,
        string $idempotencyKey,
        ?User $actor = null,
        ?string $reason = null,
    ): BillingCreditAllocation {
        $verifiedPaymentReference = trim($verifiedPaymentReference);
        if ($verifiedPaymentReference === '') {
            throw new InvalidArgumentException('Verified payment reference is required before allocating purchased credits.');
        }

        return $this->allocate(
            business: $business,
            source: CreditAllocationSource::Purchased,
            amount: Money::of($amount, 'Purchased credit amount'),
            idempotencyKey: $idempotencyKey,
            actor: $actor,
            reason: $reason ?? 'Purchased prepaid AI credits after verified payment',
            purchaseReference: $verifiedPaymentReference,
        );
    }

    public function allocateAdminAdjustment(
        Business $business,
        string $amount,
        string $idempotencyKey,
        string $reason,
        User $actor,
    ): BillingCreditAllocation {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Admin credit adjustments require a reason.');
        }

        return $this->allocate(
            business: $business,
            source: CreditAllocationSource::AdminAdjustment,
            amount: Money::of($amount, 'Adjustment amount'),
            idempotencyKey: $idempotencyKey,
            actor: $actor,
            reason: $reason,
            purchaseReference: null,
        );
    }

    private function allocate(
        Business $business,
        CreditAllocationSource $source,
        string $amount,
        string $idempotencyKey,
        ?User $actor,
        ?string $reason,
        ?string $purchaseReference,
    ): BillingCreditAllocation {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Credit allocation idempotency key is required.');
        }

        if (Money::compare($amount, Money::zero()) <= 0) {
            throw new InvalidArgumentException('Credit allocation amount must be greater than zero.');
        }

        $owner = $this->billingOwners->resolveForBusiness($business);

        $existing = BillingCreditAllocation::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where(function ($q) use ($business, $owner): void {
                $q->where('business_id', $business->id)
                    ->orWhere('billing_owner_id', $owner->id);
            })
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $months = (int) match ($source) {
            CreditAllocationSource::Purchased => config('sellora.billing.purchased_credit_expiry_months', 3),
            CreditAllocationSource::Renewal => config('sellora.billing.renewal_credit_expiry_months', 3),
            default => config('sellora.billing.welcome_credit_expiry_months', 3),
        };

        $allocatedAt = CarbonImmutable::now('Asia/Colombo');
        $expiresAt = $allocatedAt->addMonthsNoOverflow(max(1, $months))->utc();

        try {
            return DB::transaction(function () use (
                $business,
                $source,
                $amount,
                $idempotencyKey,
                $actor,
                $reason,
                $purchaseReference,
                $allocatedAt,
                $expiresAt,
                $owner,
            ): BillingCreditAllocation {
                $existing = BillingCreditAllocation::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->where(function ($q) use ($business, $owner): void {
                        $q->where('business_id', $business->id)
                            ->orWhere('billing_owner_id', $owner->id);
                    })
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }

                $allocation = BillingCreditAllocation::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'source' => $source,
                    'original_amount' => $amount,
                    'remaining_amount' => $amount,
                    'currency' => 'LKR',
                    'allocated_at' => $allocatedAt->utc(),
                    'expires_at' => $expiresAt,
                    'idempotency_key' => $idempotencyKey,
                    'purchase_reference' => $purchaseReference,
                    'is_restricted' => false,
                    'allocated_by_user_id' => $actor?->id,
                    'reason' => $reason,
                    'metadata' => [
                        'expiry_convention' => 'add_months_no_overflow_asia_colombo',
                    ],
                ]);

                BillingCreditLedgerEntry::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'entry_type' => CreditLedgerEntryType::Allocation,
                    'amount' => $amount,
                    'currency' => 'LKR',
                    'allocation_id' => $allocation->id,
                    'reservation_id' => null,
                    'idempotency_key' => 'alloc:'.$idempotencyKey,
                    'reason' => $reason,
                    'actor_user_id' => $actor?->id,
                    'metadata' => [
                        'source' => $source->value,
                    ],
                    'occurred_at' => $allocatedAt->utc(),
                ]);

                return $allocation;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = BillingCreditAllocation::query()
                ->where('idempotency_key', $idempotencyKey)
                ->where(function ($q) use ($business, $owner): void {
                    $q->where('business_id', $business->id)
                        ->orWhere('billing_owner_id', $owner->id);
                })
                ->first();
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Credit allocation unique constraint violated but row was not found.');
        }
    }
}
