<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingSubscriptionStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manual subscription period records for AI eligibility.
 *
 * Does not collect payment. Platform admins record verified paid periods only.
 */
class SubscriptionBillingService
{
    public const PERIOD_RULE_CONTINUED = 'continued_from_paid_through';

    public const PERIOD_RULE_ANCHORED = 'anchored_to_previous_period_end';

    public const PERIOD_RULE_STARTED_AT_PAYMENT = 'started_at_payment';

    public function __construct(
        private readonly CreditAllocationService $credits,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionPricing $pricing,
    ) {}

    /**
     * @return array{
     *     eligible: bool,
     *     code: string,
     *     reason: string|null,
     *     subscription: ?BillingSubscription,
     *     access_through: ?string
     * }
     */
    public function evaluateEligibility(Business $business, ?DateTimeInterface $at = null): array
    {
        $at = CarbonImmutable::instance($at ?? now())->utc();
        $subscription = $this->currentSubscription($business, $at);

        if ($subscription === null) {
            return [
                'eligible' => false,
                'code' => 'no_subscription',
                'reason' => 'No subscription period is recorded for this billing owner.',
                'subscription' => null,
                'access_through' => null,
            ];
        }

        if ($subscription->status === BillingSubscriptionStatus::Suspended) {
            return [
                'eligible' => false,
                'code' => 'subscription_suspended',
                'reason' => 'Subscription is suspended. Unexpired credits are preserved but cannot be spent.',
                'subscription' => $subscription,
                'access_through' => null,
            ];
        }

        if ($subscription->status === BillingSubscriptionStatus::PastDue) {
            return [
                'eligible' => false,
                'code' => 'subscription_past_due',
                'reason' => 'Subscription renewal failed. Automated AI is paused until the business becomes eligible again.',
                'subscription' => $subscription,
                'access_through' => null,
            ];
        }

        if ($subscription->status === BillingSubscriptionStatus::Expired
            || $at->greaterThanOrEqualTo(CarbonImmutable::instance($subscription->current_period_ends_at)->utc())
        ) {
            return [
                'eligible' => false,
                'code' => 'subscription_expired',
                'reason' => 'Subscription period has ended. Automated AI is paused until the business becomes eligible again.',
                'subscription' => $subscription,
                'access_through' => $subscription->current_period_ends_at?->toIso8601String(),
            ];
        }

        if ($subscription->status === BillingSubscriptionStatus::Cancelled) {
            // Cancellation preserves access through the already-paid period.
            return [
                'eligible' => true,
                'code' => 'cancelled_access_until_period_end',
                'reason' => null,
                'subscription' => $subscription,
                'access_through' => $subscription->current_period_ends_at?->toIso8601String(),
            ];
        }

        if ($subscription->status === BillingSubscriptionStatus::Active) {
            return [
                'eligible' => true,
                'code' => 'ok',
                'reason' => null,
                'subscription' => $subscription,
                'access_through' => $subscription->current_period_ends_at?->toIso8601String(),
            ];
        }

        return [
            'eligible' => false,
            'code' => 'subscription_ineligible',
            'reason' => 'Subscription status does not allow AI processing.',
            'subscription' => $subscription,
            'access_through' => null,
        ];
    }

    public function currentSubscription(Business $business, ?DateTimeInterface $at = null): ?BillingSubscription
    {
        $at = CarbonImmutable::instance($at ?? now())->utc();
        $owner = $this->billingOwners->resolveForBusiness($business);

        return BillingSubscription::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('current_period_starts_at', '<=', $at)
            ->orderByDesc('current_period_starts_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Activate or renew a paid period after offline/admin-verified payment.
     * Allocates one-time welcome credits on the first successful activation and
     * renewal credits on each verified paid period after it.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function activatePaidPeriod(
        Business $business,
        string $idempotencyKey,
        DateTimeInterface $periodStartsAt,
        DateTimeInterface $periodEndsAt,
        ?User $actor = null,
        ?string $paymentReference = null,
        ?string $paymentMethod = null,
        bool $continueFromCurrentPeriod = false,
        array $metadata = [],
    ): BillingSubscription {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Subscription idempotency key is required.');
        }

        $owner = $this->billingOwners->resolveForBusiness($business);

        $existing = $this->findByIdempotencyKey($business, $owner, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        $price = $this->pricing->amount();

        return $this->createPeriodOnce(
            business: $business,
            owner: $owner,
            idempotencyKey: $idempotencyKey,
            resolvePeriod: function () use ($owner, $periodStartsAt, $periodEndsAt, $continueFromCurrentPeriod): array {
                $periodStart = CarbonImmutable::instance($periodStartsAt)->utc();
                $periodEnd = CarbonImmutable::instance($periodEndsAt)->utc();
                if ($continueFromCurrentPeriod) {
                    $periodStart = $this->continuationStart($owner, $periodStart, $periodEnd);
                }

                return [$periodStart, $periodEnd, []];
            },
            priceAmount: $price,
            currency: $this->pricing->currency(),
            actor: $actor,
            metadata: [
                'payment_reference' => $paymentReference,
                'payment_verified' => $paymentReference !== null && $paymentReference !== '',
            ] + ($paymentMethod !== null ? ['payment_method' => $paymentMethod] : []) + $metadata,
        );
    }

    /**
     * Record one verified, already-matched payment as the owner's next paid month.
     *
     * Period rule (evaluated under the billing-owner lock, so concurrent payments
     * chain instead of overlapping):
     * - Paid-through date still in the future (early / on-time renewal): the new
     *   period starts exactly at that date — no overlap, no gap.
     * - Paid-through date passed less than $anchorGraceDays ago (e.g. a PayHere
     *   retry that succeeded a few days late): the new period starts at the
     *   previous end so periods stay aligned with the provider billing cycle.
     * - Otherwise (late renewal / reactivation / first subscription): the period
     *   starts at the payment time. Lapsed time is never back-filled.
     *
     * Repeating the same idempotency key returns the existing period, so a
     * payment can extend the subscription and grant renewal credits at most once.
     * Welcome credits remain one-time.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function activateNextPaidPeriod(
        Business $business,
        string $idempotencyKey,
        string $paidAmount,
        string $paidCurrency,
        string $paymentReference,
        string $paymentMethod,
        ?User $actor = null,
        int $anchorGraceDays = 0,
        array $metadata = [],
        ?DateTimeInterface $paidAt = null,
    ): BillingSubscription {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Subscription idempotency key is required.');
        }

        $paymentReference = trim($paymentReference);
        if ($paymentReference === '') {
            throw new InvalidArgumentException('A verified payment reference is required to activate a paid period.');
        }

        $paidAmount = Money::of($paidAmount, 'Paid amount');
        if (Money::compare($paidAmount, Money::zero()) <= 0) {
            throw new InvalidArgumentException('Paid amount must be greater than zero.');
        }

        $paidCurrency = strtoupper(trim($paidCurrency));
        if (preg_match('/^[A-Z]{3}$/', $paidCurrency) !== 1) {
            throw new InvalidArgumentException('Paid currency must be a 3-letter code.');
        }

        $owner = $this->billingOwners->resolveForBusiness($business);

        $existing = $this->findByIdempotencyKey($business, $owner, $idempotencyKey);
        if ($existing !== null) {
            return $existing;
        }

        $planCode = $this->pricing->planCode();

        return $this->createPeriodOnce(
            business: $business,
            owner: $owner,
            idempotencyKey: $idempotencyKey,
            resolvePeriod: function () use ($owner, $anchorGraceDays, $paidAt): array {
                $now = CarbonImmutable::instance($paidAt ?? now())->utc();
                $paidThrough = $this->latestPaidThrough($owner);

                if ($paidThrough !== null && $paidThrough->greaterThan($now)) {
                    $start = $paidThrough;
                    $rule = self::PERIOD_RULE_CONTINUED;
                } elseif ($paidThrough !== null
                    && $anchorGraceDays > 0
                    && $paidThrough->greaterThanOrEqualTo($now->subDays($anchorGraceDays))
                ) {
                    $start = $paidThrough;
                    $rule = self::PERIOD_RULE_ANCHORED;
                } else {
                    $start = $now;
                    $rule = self::PERIOD_RULE_STARTED_AT_PAYMENT;
                }

                return [$start, $start->addMonthNoOverflow(), ['period_rule' => $rule]];
            },
            priceAmount: $paidAmount,
            currency: $paidCurrency,
            actor: $actor,
            metadata: [
                'payment_reference' => $paymentReference,
                'payment_verified' => true,
                'payment_method' => $paymentMethod,
            ] + $metadata,
            planCode: $planCode,
        );
    }

    /**
     * Latest end of any eligible (active or cancelled-but-paid) period for the owner.
     */
    public function paidThroughFor(Business $business): ?CarbonImmutable
    {
        return $this->latestPaidThrough($this->billingOwners->resolveForBusiness($business));
    }

    /**
     * Verified subscription payments of the business's billing owner, newest first.
     *
     * @return LengthAwarePaginator<int, BillingSubscription>
     */
    public function paymentHistory(Business $business, int $perPage = 12): LengthAwarePaginator
    {
        $owner = $this->billingOwners->resolveForBusiness($business);

        return BillingSubscription::query()
            ->with('business:id,name')
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('metadata->payment_verified', true)
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @param  callable(): array{0: CarbonImmutable, 1: CarbonImmutable, 2: array<string, mixed>}  $resolvePeriod
     * @param  array<string, mixed>  $metadata
     */
    private function createPeriodOnce(
        Business $business,
        BillingOwner $owner,
        string $idempotencyKey,
        callable $resolvePeriod,
        string $priceAmount,
        string $currency,
        ?User $actor,
        array $metadata,
        ?string $planCode = null,
    ): BillingSubscription {
        try {
            return DB::transaction(function () use (
                $business,
                $owner,
                $idempotencyKey,
                $resolvePeriod,
                $priceAmount,
                $currency,
                $actor,
                $metadata,
                $planCode,
            ): BillingSubscription {
                // Serializes activations per billing owner so the overlap check below
                // cannot be raced by a concurrent activation with a different key.
                $this->billingOwners->lockForUpdate($owner);

                $existing = $this->findByIdempotencyKey($business, $owner, $idempotencyKey, lock: true);
                if ($existing !== null) {
                    return $existing;
                }

                [$periodStart, $periodEnd, $periodMeta] = $resolvePeriod();
                $this->assertNoOverlappingEligiblePeriod($owner, $periodStart, $periodEnd);

                // Decided under the owner lock, before this period exists.
                $isPaidRenewal = ($metadata['payment_verified'] ?? false) === true
                    && $this->hasAnyPeriod($owner);

                $subscription = BillingSubscription::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'status' => BillingSubscriptionStatus::Active,
                    'plan_code' => $planCode ?? $this->pricing->planCode(),
                    'price_amount' => $priceAmount,
                    'currency' => $currency,
                    'current_period_starts_at' => $periodStart,
                    'current_period_ends_at' => $periodEnd,
                    'idempotency_key' => $idempotencyKey,
                    'activated_by_user_id' => $actor?->id,
                    'metadata' => $metadata + $periodMeta,
                ]);

                $this->credits->allocateWelcomeCreditsOnce($business, $actor);
                if ($isPaidRenewal) {
                    $this->credits->allocateRenewalCreditsOnce($business, $subscription, $actor);
                }

                return $subscription;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = $this->findByIdempotencyKey($business, $owner, $idempotencyKey);
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Subscription unique constraint violated but row was not found.');
        }
    }

    private function findByIdempotencyKey(
        Business $business,
        BillingOwner $owner,
        string $idempotencyKey,
        bool $lock = false,
    ): ?BillingSubscription {
        return BillingSubscription::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where(function ($q) use ($business, $owner): void {
                $q->where('business_id', $business->id)
                    ->orWhere('billing_owner_id', $owner->id);
            })
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    private function hasAnyPeriod(BillingOwner $owner): bool
    {
        return BillingSubscription::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->exists();
    }

    private function latestPaidThrough(BillingOwner $owner): ?CarbonImmutable
    {
        $latest = BillingSubscription::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->whereIn('status', [
                BillingSubscriptionStatus::Active,
                BillingSubscriptionStatus::Cancelled,
            ])
            ->max('current_period_ends_at');

        return $latest === null ? null : CarbonImmutable::parse((string) $latest, 'UTC')->utc();
    }

    public function cancelAtPeriodEnd(Business $business, ?User $actor = null): BillingSubscription
    {
        return DB::transaction(function () use ($business, $actor): BillingSubscription {
            $subscription = $this->currentSubscription($business);
            if ($subscription === null) {
                throw new BillingException('No subscription exists to cancel.');
            }

            $locked = BillingSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BillingSubscriptionStatus::Cancelled) {
                return $locked;
            }

            $locked->status = BillingSubscriptionStatus::Cancelled;
            $locked->cancelled_at = now()->utc();
            $meta = $locked->metadata ?? [];
            $meta['cancelled_by_user_id'] = $actor?->id;
            $locked->metadata = $meta;
            $locked->save();

            return $locked;
        });
    }

    public function markSuspended(Business $business, ?User $actor = null): BillingSubscription
    {
        return DB::transaction(function () use ($business, $actor): BillingSubscription {
            $subscription = $this->currentSubscription($business);
            if ($subscription === null) {
                throw new BillingException('No subscription exists to suspend.');
            }

            $locked = BillingSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            $locked->status = BillingSubscriptionStatus::Suspended;
            $locked->suspended_at = now()->utc();
            $meta = $locked->metadata ?? [];
            $meta['suspended_by_user_id'] = $actor?->id;
            $locked->metadata = $meta;
            $locked->save();

            return $locked;
        });
    }

    public function markPastDue(Business $business): BillingSubscription
    {
        return DB::transaction(function () use ($business): BillingSubscription {
            $subscription = $this->currentSubscription($business);
            if ($subscription === null) {
                throw new BillingException('No subscription exists to mark past due.');
            }

            $locked = BillingSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();
            $locked->status = BillingSubscriptionStatus::PastDue;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Provider-scoped past-due: only applies when the owner's current period is one
     * of $ownedPeriodIds (periods funded by the reporting provider subscription).
     * Returns null when the current period belongs to another provider/subscription.
     *
     * @param  list<int>  $ownedPeriodIds
     */
    public function markPastDueIfCurrentPeriodOwned(Business $business, array $ownedPeriodIds): ?BillingSubscription
    {
        return $this->transitionCurrentPeriodIfOwned($business, $ownedPeriodIds, function (BillingSubscription $locked): void {
            $locked->status = BillingSubscriptionStatus::PastDue;
        });
    }

    /**
     * Provider-scoped cancellation; see markPastDueIfCurrentPeriodOwned().
     *
     * @param  list<int>  $ownedPeriodIds
     */
    public function cancelAtPeriodEndIfCurrentPeriodOwned(Business $business, array $ownedPeriodIds, ?User $actor = null): ?BillingSubscription
    {
        return $this->transitionCurrentPeriodIfOwned($business, $ownedPeriodIds, function (BillingSubscription $locked) use ($actor): void {
            if ($locked->status === BillingSubscriptionStatus::Cancelled) {
                return;
            }

            $locked->status = BillingSubscriptionStatus::Cancelled;
            $locked->cancelled_at = now()->utc();
            $meta = $locked->metadata ?? [];
            $meta['cancelled_by_user_id'] = $actor?->id;
            $locked->metadata = $meta;
        });
    }

    /**
     * @param  list<int>  $ownedPeriodIds
     * @param  callable(BillingSubscription): void  $mutate
     */
    private function transitionCurrentPeriodIfOwned(Business $business, array $ownedPeriodIds, callable $mutate): ?BillingSubscription
    {
        $ownedPeriodIds = array_values(array_unique(array_map('intval', $ownedPeriodIds)));
        if ($ownedPeriodIds === []) {
            return null;
        }

        return DB::transaction(function () use ($business, $ownedPeriodIds, $mutate): ?BillingSubscription {
            $this->billingOwners->lockForUpdate($this->billingOwners->resolveForBusiness($business));

            $current = $this->currentSubscription($business);
            if ($current === null || ! in_array((int) $current->id, $ownedPeriodIds, true)) {
                return null;
            }

            $locked = BillingSubscription::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();
            $mutate($locked);
            $locked->save();

            return $locked;
        });
    }

    /**
     * Renewal periods start where the current eligible period ends when the
     * provider-reported start falls slightly inside it (clock/boundary skew).
     */
    private function continuationStart(
        BillingOwner $owner,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
    ): CarbonImmutable {
        $latestEnd = BillingSubscription::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->whereIn('status', [
                BillingSubscriptionStatus::Active,
                BillingSubscriptionStatus::Cancelled,
            ])
            ->where('current_period_starts_at', '<', $periodEnd)
            ->where('current_period_ends_at', '>', $periodStart)
            ->max('current_period_ends_at');

        if ($latestEnd === null) {
            return $periodStart;
        }

        $latestEnd = CarbonImmutable::parse((string) $latestEnd, 'UTC')->utc();

        return $latestEnd->greaterThan($periodStart) && $latestEnd->lessThan($periodEnd)
            ? $latestEnd
            : $periodStart;
    }

    private function assertNoOverlappingEligiblePeriod(
        BillingOwner $owner,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
    ): void {
        $candidates = BillingSubscription::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->whereIn('status', [
                BillingSubscriptionStatus::Active,
                BillingSubscriptionStatus::Cancelled,
            ])
            ->where('current_period_starts_at', '<', $periodEnd)
            ->where('current_period_ends_at', '>', $periodStart)
            ->get();

        foreach ($candidates as $candidate) {
            $eligibleAtStart = match ($candidate->status) {
                BillingSubscriptionStatus::Active => true,
                BillingSubscriptionStatus::Cancelled => CarbonImmutable::instance($candidate->current_period_ends_at)->utc()->greaterThan($periodStart),
                default => false,
            };

            if ($eligibleAtStart) {
                throw new BillingException(
                    'This billing owner already has an eligible subscription period that overlaps the requested dates.'
                );
            }
        }
    }
}
