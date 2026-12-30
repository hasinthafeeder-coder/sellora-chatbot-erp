<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\AiUsageBillingPeriodSummary;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Pre-flight AI usage eligibility for the hybrid billing foundation.
 *
 * Aligns with approved billing baseline: do not call the centralized AI provider
 * when the business is not eligible. Does not invent prepaid packs, payment
 * gateways, or subscription card checkout.
 *
 * Enforcement is config-gated (`sellora.billing.ai_eligibility_enforcement`) so
 * local/dev suites without assigned plans keep working until production enables it.
 */
class AiUsageEligibilityService
{
    private const GENERATION_LOCK_SECONDS = 60;

    private const GENERATION_LOCK_WAIT_SECONDS = 20;

    public function __construct(
        private readonly BillingPlanService $plans,
        private readonly BillingPeriodResolver $periods,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly CreditAccountService $credits,
        private readonly AiCreditMeteringService $creditMetering,
        private readonly BillingOwnerService $billingOwners,
        private readonly LowCreditNotificationService $lowCreditNotifications,
    ) {}

    public function enforcementEnabled(): bool
    {
        return (bool) config('sellora.billing.ai_eligibility_enforcement', false);
    }

    public function creditMeteringEnforcementEnabled(): bool
    {
        return $this->creditMetering->meteringEnabled()
            && $this->creditMetering->enforcementEnabled();
    }

    /**
     * @return array{
     *     eligible: bool,
     *     enforcement_enabled: bool,
     *     would_block: bool,
     *     code: string,
     *     reason: string|null,
     *     plan_configured: bool,
     *     remaining_allowance: int|null,
     *     included_allowance: int|null,
     *     extra_unit_rate: string|null,
     *     allows_extra_usage: bool,
     *     hard_capped: bool,
     *     customer_message: string|null
     * }
     */
    public function evaluate(Business $business, ?DateTimeInterface $moment = null, bool $lockSummary = false): array
    {
        $moment = $moment ?? now();
        $enforcement = $this->enforcementEnabled();
        $creditEnforcement = $this->creditMeteringEnforcementEnabled();

        // V1.1 subscription + credit gates (when credit metering enforcement is on).
        if ($creditEnforcement) {
            try {
                $this->billingOwners->resolveForBusiness($business);
            } catch (InvalidArgumentException) {
                return $this->creditBlock(
                    'no_billing_owner',
                    'This business has no billing owner, so AI usage cannot be charged.',
                    'Automated AI replies are paused because this business is not currently eligible for AI processing.',
                );
            }

            $subscription = $this->subscriptions->evaluateEligibility($business, $moment);
            if (! $subscription['eligible']) {
                return $this->creditBlock(
                    $subscription['code'],
                    $subscription['reason'],
                    'Automated AI replies are paused because this business is not currently eligible for AI processing.',
                    $this->credits->balance($business, false, $moment),
                );
            }

            $balance = $this->credits->balance($business, true, $moment);
            $nextCall = $this->creditMetering->checkNextCall($balance, $moment);
            if (! $nextCall['allowed']) {
                return $this->creditBlock(
                    $nextCall['code'],
                    $nextCall['reason'],
                    $nextCall['customer_message'],
                    $balance,
                    hardCapped: $nextCall['code'] === 'insufficient_credits',
                );
            }
        }

        $plan = $this->plans->currentActivePlan($business, $moment);

        if ($plan === null) {
            // When only credit metering is the commercial model, missing hybrid plans
            // should not block if credit enforcement already passed (or is off).
            if ($this->creditMetering->meteringEnabled() && ! $enforcement) {
                return [
                    'eligible' => true,
                    'enforcement_enabled' => false,
                    'would_block' => false,
                    'code' => 'ok_credit_metering',
                    'reason' => null,
                    'plan_configured' => false,
                    'remaining_allowance' => null,
                    'included_allowance' => null,
                    'extra_unit_rate' => null,
                    'allows_extra_usage' => false,
                    'hard_capped' => false,
                    'customer_message' => null,
                ];
            }

            return $this->withEnforcementGate([
                'eligible' => false,
                'enforcement_enabled' => $enforcement,
                'would_block' => $enforcement,
                'code' => 'no_active_plan',
                'reason' => 'No active billing plan is assigned to this business.',
                'plan_configured' => false,
                'remaining_allowance' => null,
                'included_allowance' => null,
                'extra_unit_rate' => null,
                'allows_extra_usage' => false,
                'hard_capped' => false,
                'customer_message' => 'Automated AI replies are paused until a billing plan is assigned for this business.',
            ], $enforcement);
        }

        $period = $this->periods->resolve($business, $moment);
        $summaryQuery = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->where('period_key', $period['period_key']);

        if ($lockSummary) {
            $summaryQuery->lockForUpdate();
        }

        $summary = $summaryQuery->first();

        $included = (int) $plan->included_units;
        $consumed = $summary !== null ? (int) $summary->included_units_consumed : 0;
        $remaining = max(0, $included - $consumed);
        $extraRate = Money::of($plan->extra_unit_rate, 'Extra usage rate');
        $allowsExtra = Money::compare($extraRate, Money::zero()) !== 0;
        $hardCapped = $remaining === 0 && ! $allowsExtra;

        if ($hardCapped) {
            return $this->withEnforcementGate([
                'eligible' => false,
                'enforcement_enabled' => $enforcement,
                'would_block' => $enforcement,
                'code' => 'hard_capped',
                'reason' => 'Included AI allowance is exhausted and this plan does not allow extra usage.',
                'plan_configured' => true,
                'remaining_allowance' => $remaining,
                'included_allowance' => $included,
                'extra_unit_rate' => $extraRate,
                'allows_extra_usage' => false,
                'hard_capped' => true,
                'customer_message' => 'Automated AI replies are paused because this business has reached its AI usage limit for the current period.',
            ], $enforcement);
        }

        return [
            'eligible' => true,
            'enforcement_enabled' => $enforcement,
            'would_block' => false,
            'code' => 'ok',
            'reason' => null,
            'plan_configured' => true,
            'remaining_allowance' => $remaining,
            'included_allowance' => $included,
            'extra_unit_rate' => $extraRate,
            'allows_extra_usage' => $allowsExtra,
            'hard_capped' => false,
            'customer_message' => null,
        ];
    }

    /**
     * Call when a customer message got no AI because of billing. Tells the owner when the
     * credits are the reason; this also covers credits that ran out by expiring.
     */
    public function reportBlocked(Business $business, string $code): void
    {
        if ($code === 'insufficient_credits') {
            $this->lowCreditNotifications->notifyQuietly($business);
        }
    }

    /**
     * @param  array<string, mixed>|null  $balance
     * @return array<string, mixed>
     */
    private function creditBlock(
        string $code,
        ?string $reason,
        ?string $customerMessage,
        ?array $balance = null,
        bool $hardCapped = false,
    ): array {
        return [
            'eligible' => false,
            'enforcement_enabled' => true,
            'would_block' => true,
            'code' => $code,
            'reason' => $reason,
            'plan_configured' => true,
            'remaining_allowance' => null,
            'included_allowance' => null,
            'extra_unit_rate' => null,
            'allows_extra_usage' => false,
            'hard_capped' => $hardCapped,
            'customer_message' => $customerMessage,
            'credit_balance' => $balance,
        ];
    }

    /**
     * Run a generation callback under a concurrency guard when enforcement is on
     * and the tenant plan has a finite (non-extra) allowance.
     *
     * Prevents TOCTOU races where concurrent requests each see remaining=1 and
     * both call the AI provider past a hard cap. Plans that allow extra usage
     * are intentionally not serialized.
     *
     * @template T
     * @param  Closure(array{
     *     eligible: bool,
     *     enforcement_enabled: bool,
     *     would_block: bool,
     *     code: string,
     *     reason: string|null,
     *     plan_configured: bool,
     *     remaining_allowance: int|null,
     *     included_allowance: int|null,
     *     extra_unit_rate: string|null,
     *     allows_extra_usage: bool,
     *     hard_capped: bool,
     *     customer_message: string|null
     * }): T  $callback
     * @return T
     */
    public function withGenerationEligibility(Business $business, Closure $callback): mixed
    {
        $run = function () use ($business, $callback): mixed {
            $eligibility = DB::transaction(
                fn () => $this->evaluate($business, lockSummary: true),
            );

            return $callback($eligibility);
        };

        if (! $this->enforcementEnabled()) {
            return $run();
        }

        $plan = $this->plans->currentActivePlan($business);
        if ($plan === null) {
            return $run();
        }

        $allowsExtra = Money::compare(
            Money::of($plan->extra_unit_rate, 'Extra usage rate'),
            Money::zero(),
        ) !== 0;

        if ($allowsExtra) {
            return $run();
        }

        $period = $this->periods->resolve($business, now());
        $lockKey = 'ai.eligibility.gen.'.$business->id.'.'.$period['period_key'];

        try {
            return Cache::lock($lockKey, self::GENERATION_LOCK_SECONDS)
                ->block(self::GENERATION_LOCK_WAIT_SECONDS, $run);
        } catch (LockTimeoutException $e) {
            return $this->failClosedOnLockFailure(
                business: $business,
                periodKey: $period['period_key'],
                planIncludedUnits: (int) $plan->included_units,
                planExtraUnitRate: (string) $plan->extra_unit_rate,
                callback: $callback,
                error: $e,
                code: 'eligibility_lock_timeout',
                reason: 'AI eligibility lock timed out while checking a finite allowance plan.',
            );
        } catch (Throwable $e) {
            // Redis down, store without locks, or unexpected lock-driver failures.
            // Fail closed under enforcement so concurrent workers cannot race a hard cap.
            return $this->failClosedOnLockFailure(
                business: $business,
                periodKey: $period['period_key'],
                planIncludedUnits: (int) $plan->included_units,
                planExtraUnitRate: (string) $plan->extra_unit_rate,
                callback: $callback,
                error: $e,
                code: 'eligibility_lock_unavailable',
                reason: 'AI eligibility lock could not be acquired for a finite allowance plan.',
            );
        }
    }

    /**
     * @param  Closure(array{
     *     eligible: bool,
     *     enforcement_enabled: bool,
     *     would_block: bool,
     *     code: string,
     *     reason: string|null,
     *     plan_configured: bool,
     *     remaining_allowance: int|null,
     *     included_allowance: int|null,
     *     extra_unit_rate: string|null,
     *     allows_extra_usage: bool,
     *     hard_capped: bool,
     *     customer_message: string|null
     * }): mixed  $callback
     */
    private function failClosedOnLockFailure(
        Business $business,
        string $periodKey,
        int $planIncludedUnits,
        string $planExtraUnitRate,
        Closure $callback,
        Throwable $error,
        string $code,
        string $reason,
    ): mixed {
        Log::warning('billing.ai_eligibility.lock_failure', [
            'business_id' => $business->id,
            'period_key' => $periodKey,
            'code' => $code,
            'error_class' => class_basename($error),
            'cache_store' => (string) config('cache.default'),
        ]);

        return $callback($this->withEnforcementGate([
            'eligible' => false,
            'enforcement_enabled' => true,
            'would_block' => true,
            'code' => $code,
            'reason' => $reason,
            'plan_configured' => true,
            'remaining_allowance' => null,
            'included_allowance' => $planIncludedUnits,
            'extra_unit_rate' => Money::of($planExtraUnitRate, 'Extra usage rate'),
            'allows_extra_usage' => false,
            'hard_capped' => false,
            'customer_message' => 'Automated AI replies are temporarily unavailable. Please try again shortly.',
        ], true));
    }

    /**
     * When enforcement is off, report the gap but do not block AI generation.
     *
     * @param  array{
     *     eligible: bool,
     *     enforcement_enabled: bool,
     *     would_block: bool,
     *     code: string,
     *     reason: string|null,
     *     plan_configured: bool,
     *     remaining_allowance: int|null,
     *     included_allowance: int|null,
     *     extra_unit_rate: string|null,
     *     allows_extra_usage: bool,
     *     hard_capped: bool,
     *     customer_message: string|null
     * }  $payload
     * @return array{
     *     eligible: bool,
     *     enforcement_enabled: bool,
     *     would_block: bool,
     *     code: string,
     *     reason: string|null,
     *     plan_configured: bool,
     *     remaining_allowance: int|null,
     *     included_allowance: int|null,
     *     extra_unit_rate: string|null,
     *     allows_extra_usage: bool,
     *     hard_capped: bool,
     *     customer_message: string|null
     * }
     */
    private function withEnforcementGate(array $payload, bool $enforcement): array
    {
        if ($enforcement) {
            return $payload;
        }

        $payload['eligible'] = true;
        $payload['would_block'] = false;
        $payload['customer_message'] = null;

        return $payload;
    }
}
