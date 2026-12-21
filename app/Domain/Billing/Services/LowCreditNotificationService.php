<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingLowCreditNotification;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deduplicated ~90% credit consumption notification for the business owner/contact.
 *
 * Threshold is evaluated against currently unexpired allocations' original allowance
 * (sum of original_amount for unexpired rows). A new cycle starts when a new
 * allocation is added (cycle key includes latest allocation id).
 *
 * Outbound delivery channels are not configured in this release — events are recorded.
 */
class LowCreditNotificationService
{
    public function __construct(
        private readonly CreditAccountService $credits,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly SecurityAuditLogger $audit,
        private readonly BillingOwnerService $billingOwners,
    ) {}

    public function maybeNotify(Business $business): ?BillingLowCreditNotification
    {
        $threshold = (float) config('sellora.billing.low_credit_threshold_percent', 90);
        $eligibility = $this->subscriptions->evaluateEligibility($business);
        $balance = $this->credits->balance($business, $eligibility['eligible']);
        $billingOwner = $this->billingOwners->resolveForBusiness($business);

        $cycle = $this->currentCycle($billingOwner);
        if ($cycle === null) {
            return null;
        }

        $allowance = $cycle['allowance'];
        $remaining = $balance['spendable'];
        if (Money::compare($allowance, Money::zero()) <= 0) {
            return null;
        }

        $consumed = Money::subtract($allowance, Money::add($remaining, $balance['reserved']));
        if (Money::compare($consumed, Money::zero()) < 0) {
            $consumed = Money::zero();
        }

        $percent = BigDecimal::of($consumed)
            ->multipliedBy(100)
            ->dividedBy(BigDecimal::of($allowance), 4, RoundingMode::HalfUp);

        if ($percent->isLessThan($threshold)) {
            return null;
        }

        $thresholdKey = 'approx_'.$threshold.'_percent';

        $existing = BillingLowCreditNotification::query()
            ->where(function ($q) use ($business, $billingOwner): void {
                $q->where('billing_owner_id', $billingOwner->id)
                    ->orWhere(function ($legacy) use ($business): void {
                        $legacy->whereNull('billing_owner_id')
                            ->where('business_id', $business->id);
                    });
            })
            ->where('threshold_key', $thresholdKey)
            ->where('cycle_key', $cycle['cycle_key'])
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use (
                $business,
                $thresholdKey,
                $cycle,
                $threshold,
                $allowance,
                $consumed,
                $billingOwner,
            ): BillingLowCreditNotification {
                $existing = BillingLowCreditNotification::query()
                    ->where(function ($q) use ($business, $billingOwner): void {
                        $q->where('billing_owner_id', $billingOwner->id)
                            ->orWhere(function ($legacy) use ($business): void {
                                $legacy->whereNull('billing_owner_id')
                                    ->where('business_id', $business->id);
                            });
                    })
                    ->where('threshold_key', $thresholdKey)
                    ->where('cycle_key', $cycle['cycle_key'])
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }

                $contactUser = $this->resolveOwnerContact($business);

                $notification = BillingLowCreditNotification::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $billingOwner->id,
                    'threshold_key' => $thresholdKey,
                    'cycle_key' => $cycle['cycle_key'],
                    'threshold_percent' => number_format($threshold, 2, '.', ''),
                    'allowance_amount' => $allowance,
                    'consumed_amount' => $consumed,
                    'channel' => 'recorded_event',
                    'delivery_status' => 'recorded_no_outbound_channel',
                    'notified_at' => now()->utc(),
                    'metadata' => [
                        'owner_user_id' => $contactUser?->id,
                        'note' => 'Outbound notification channel is not configured; event retained for operator follow-up.',
                    ],
                ]);

                $this->audit->record(
                    'billing.low_credit_threshold',
                    user: $contactUser,
                    business: $business,
                    metadata: [
                        'threshold_key' => $thresholdKey,
                        'cycle_key' => $cycle['cycle_key'],
                        'allowance' => $allowance,
                        'consumed' => $consumed,
                    ],
                );

                Log::info('billing.low_credit_threshold_recorded', [
                    'business_id' => $business->id,
                    'threshold_key' => $thresholdKey,
                    'cycle_key' => $cycle['cycle_key'],
                ]);

                return $notification;
            });
        } catch (UniqueConstraintViolationException) {
            return BillingLowCreditNotification::query()
                ->where(function ($q) use ($business, $billingOwner): void {
                    $q->where('billing_owner_id', $billingOwner->id)
                        ->orWhere(function ($legacy) use ($business): void {
                            $legacy->whereNull('billing_owner_id')
                                ->where('business_id', $business->id);
                        });
                })
                ->where('threshold_key', $thresholdKey)
                ->where('cycle_key', $cycle['cycle_key'])
                ->first();
        }
    }

    /**
     * @return array{cycle_key: string, allowance: string}|null
     */
    private function currentCycle(BillingOwner $billingOwner): ?array
    {
        $at = CarbonImmutable::now()->utc();
        $allocations = BillingCreditAllocation::query()
            ->tap(fn ($q) => $this->billingOwners->applyOwnerPoolScope($q, $billingOwner))
            ->where('expires_at', '>', $at)
            ->where('is_restricted', false)
            ->orderByDesc('id')
            ->get();

        if ($allocations->isEmpty()) {
            return null;
        }

        $allowance = Money::zero();
        foreach ($allocations as $allocation) {
            $allowance = Money::add($allowance, Money::of($allocation->original_amount, 'Allowance'));
        }

        $latestId = (int) $allocations->first()->id;

        return [
            'cycle_key' => 'alloc_cycle:'.$latestId,
            'allowance' => $allowance,
        ];
    }

    /**
     * Earliest active membership user — does not invent owner roles.
     */
    private function resolveOwnerContact(Business $business): ?User
    {
        $membership = BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if ($membership === null) {
            return null;
        }

        return User::query()->find($membership->user_id);
    }
}
