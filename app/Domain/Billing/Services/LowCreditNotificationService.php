<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingLowCreditNotification;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Low and used-up AI credit state, and one warning for each per billing owner and cycle.
 *
 * Allowance is the original amount of all unexpired allocations. A new allocation
 * (renewal or top-up) starts a new cycle, so the owner can be warned again.
 */
class LowCreditNotificationService
{
    public const OK = 'ok';

    public const LOW = 'low';

    public const EXHAUSTED = 'exhausted';

    private const EXHAUSTED_KEY = 'exhausted';

    public function __construct(
        private readonly CreditAccountService $credits,
        private readonly ProviderCostCalculator $costs,
        private readonly SubscriptionNotifier $notifier,
        private readonly SecurityAuditLogger $audit,
        private readonly BillingOwnerService $billingOwners,
    ) {}

    /**
     * Current state, whatever was sent before. Uses the pool balance, not the spendable
     * amount, because an expired subscription makes spendable zero without using credits.
     *
     * @param  array<string, mixed>|null  $balance  from CreditAccountService::balance()
     * @return array{state: string, allowance: string, available: string, consumed: string}
     */
    public function status(Business $business, ?array $balance = null): array
    {
        $balance ??= $this->credits->balance($business);
        $available = (string) $balance['total_available'];
        $allowance = $this->allowance($this->billingOwners->resolveForBusiness($business));

        $consumed = Money::subtract($allowance, $available);
        if (Money::compare($consumed, Money::zero()) < 0) {
            $consumed = Money::zero();
        }

        // Less than one call's reservation cannot be spent, so it counts as used up.
        $nextCall = $this->costs->estimateDefaultCall();
        $exhausted = Money::compare($available, Money::zero()) <= 0
            || ($nextCall['amount_lkr'] !== null && Money::compare($available, $nextCall['amount_lkr']) < 0);

        $low = BigDecimal::of($consumed)->multipliedBy(100)
            ->isGreaterThanOrEqualTo(BigDecimal::of($allowance)->multipliedBy($this->thresholdPercent()));

        return [
            'state' => $exhausted ? self::EXHAUSTED : ($low ? self::LOW : self::OK),
            'allowance' => $allowance,
            'available' => $available,
            'consumed' => $consumed,
        ];
    }

    /**
     * For chat and charging code: a failed warning must never stop either of them.
     */
    public function notifyQuietly(Business $business): void
    {
        try {
            $this->maybeNotify($business);
        } catch (Throwable $e) {
            Log::warning('billing.low_credit_notification_failed', [
                'business_id' => $business->id,
                'error_class' => class_basename($e),
            ]);
        }
    }

    public function maybeNotify(Business $business): ?BillingLowCreditNotification
    {
        $status = $this->status($business);
        if ($status['state'] === self::OK) {
            return null;
        }

        $owner = $this->billingOwners->resolveForBusiness($business);
        $cycleKey = $this->cycleKey($owner);
        if ($cycleKey === null) {
            return null; // Never had credits: nothing ran low.
        }

        $exhausted = $status['state'] === self::EXHAUSTED;
        $lowKey = 'approx_'.$this->thresholdPercent().'_percent';
        // After the "used up" warning a "running low" one for the same cycle is noise.
        $keys = $exhausted ? [self::EXHAUSTED_KEY] : [$lowKey, self::EXHAUSTED_KEY];

        try {
            return DB::transaction(function () use ($business, $owner, $status, $exhausted, $keys, $cycleKey): BillingLowCreditNotification {
                $this->billingOwners->lockForUpdate($owner);

                $existing = $this->existing($owner, $keys, $cycleKey);
                if ($existing !== null) {
                    return $existing;
                }

                return $this->send($business, $owner, $status, $exhausted, $keys[0], $cycleKey);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->existing($owner, $keys, $cycleKey);
        }
    }

    /**
     * @param  array{state: string, allowance: string, available: string, consumed: string}  $status
     */
    private function send(
        Business $business,
        BillingOwner $owner,
        array $status,
        bool $exhausted,
        string $thresholdKey,
        string $cycleKey,
    ): BillingLowCreditNotification {
        $user = User::query()->find($owner->owner_user_id);

        $notification = BillingLowCreditNotification::query()->create([
            'business_id' => $business->id,
            'billing_owner_id' => $owner->id,
            'threshold_key' => $thresholdKey,
            'cycle_key' => $cycleKey,
            'threshold_percent' => $exhausted ? '100.00' : (string) BigDecimal::of($this->thresholdPercent())->toScale(2),
            'allowance_amount' => $status['allowance'],
            'consumed_amount' => $status['consumed'],
            'channel' => 'billing_notification',
            'delivery_status' => 'recorded',
            'notified_at' => now()->utc(),
            'metadata' => ['owner_user_id' => $user?->id],
        ]);

        // Saved to the billing outbox; sent by email only when billing email is enabled.
        $this->notifier->lowCredits($business, $owner, $exhausted, $status['available'], $cycleKey);

        $this->audit->record(
            'billing.low_credit_threshold',
            user: $user,
            business: $business,
            metadata: [
                'threshold_key' => $thresholdKey,
                'cycle_key' => $cycleKey,
                'allowance' => $status['allowance'],
                'consumed' => $status['consumed'],
            ],
        );

        return $notification;
    }

    /**
     * @param  list<string>  $thresholdKeys
     */
    private function existing(BillingOwner $owner, array $thresholdKeys, string $cycleKey): ?BillingLowCreditNotification
    {
        return BillingLowCreditNotification::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->whereIn('threshold_key', $thresholdKeys)
            ->where('cycle_key', $cycleKey)
            ->first();
    }

    private function allowance(BillingOwner $owner): string
    {
        return BillingCreditAllocation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('expires_at', '>', CarbonImmutable::now()->utc())
            ->where('is_restricted', false)
            ->get(['original_amount'])
            ->reduce(
                fn (string $sum, BillingCreditAllocation $row): string => Money::add($sum, Money::of($row->original_amount, 'Allowance')),
                Money::zero(),
            );
    }

    /**
     * Includes expired allocations, so credits that ran out by expiring are reported too.
     */
    private function cycleKey(BillingOwner $owner): ?string
    {
        $latestId = BillingCreditAllocation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $owner))
            ->where('is_restricted', false)
            ->max('id');

        return $latestId === null ? null : 'alloc_cycle:'.$latestId;
    }

    private function thresholdPercent(): string
    {
        return (string) (float) config('sellora.billing.low_credit_threshold_percent', 90);
    }
}
