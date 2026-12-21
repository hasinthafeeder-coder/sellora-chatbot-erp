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
    public function __construct(
        private readonly CreditAllocationService $credits,
        private readonly BillingOwnerService $billingOwners,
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
     * Allocates one-time welcome credits on the first successful activation.
     */
    public function activatePaidPeriod(
        Business $business,
        string $idempotencyKey,
        DateTimeInterface $periodStartsAt,
        DateTimeInterface $periodEndsAt,
        ?User $actor = null,
        ?string $paymentReference = null,
    ): BillingSubscription {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Subscription idempotency key is required.');
        }

        $owner = $this->billingOwners->resolveForBusiness($business);

        $existing = BillingSubscription::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where(function ($q) use ($business, $owner): void {
                $q->where('business_id', $business->id)
                    ->orWhere('billing_owner_id', $owner->id);
            })
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $price = Money::of(
            (string) config('sellora.billing.subscription_price_lkr', '2990.00'),
            'Subscription price'
        );

        try {
            return DB::transaction(function () use (
                $business,
                $idempotencyKey,
                $periodStartsAt,
                $periodEndsAt,
                $actor,
                $paymentReference,
                $price,
                $owner,
            ): BillingSubscription {
                $existing = BillingSubscription::query()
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

                $periodStart = CarbonImmutable::instance($periodStartsAt)->utc();
                $periodEnd = CarbonImmutable::instance($periodEndsAt)->utc();
                $this->assertNoOverlappingEligiblePeriod($owner, $periodStart, $periodEnd);

                $subscription = BillingSubscription::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'status' => BillingSubscriptionStatus::Active,
                    'plan_code' => (string) config('sellora.billing.subscription_plan_code', 'sellora_standard'),
                    'price_amount' => $price,
                    'currency' => 'LKR',
                    'current_period_starts_at' => $periodStart,
                    'current_period_ends_at' => $periodEnd,
                    'idempotency_key' => $idempotencyKey,
                    'activated_by_user_id' => $actor?->id,
                    'metadata' => [
                        'payment_reference' => $paymentReference,
                        'payment_verified' => $paymentReference !== null && $paymentReference !== '',
                    ],
                ]);

                $this->credits->allocateWelcomeCreditsOnce($business, $actor);

                return $subscription;
            });
        } catch (UniqueConstraintViolationException) {
            $replay = BillingSubscription::query()
                ->where('idempotency_key', $idempotencyKey)
                ->where(function ($q) use ($business, $owner): void {
                    $q->where('business_id', $business->id)
                        ->orWhere('billing_owner_id', $owner->id);
                })
                ->first();
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Subscription unique constraint violated but row was not found.');
        }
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
