<?php

namespace App\Domain\Billing\Services;

use App\Domain\AI\Data\AiGatewayResult;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\Billing\Enums\AiUsageModality;
use App\Domain\Billing\Enums\CreditReservationStatus;
use App\Domain\Billing\Enums\ProviderCostStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\AiProviderUsageAttempt;
use App\Domain\Billing\Models\BillingOwner;
use App\Domain\Billing\Models\BillingCreditReservation;
use App\Domain\Billing\Models\BillingReportingDailySummary;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared AI credit metering: reserve → provider call outcome → settle/release → usage row.
 *
 * Customer debit uses measured provider cost × configured multiplier only when rate+FX exist.
 * Failed attempts that produce no billable customer result are not customer-debited;
 * provider-side cost is retained when measurable for platform reconciliation.
 */
class AiCreditMeteringService
{
    public function __construct(
        private readonly SubscriptionBillingService $subscriptions,
        private readonly CreditAccountService $credits,
        private readonly ProviderCostCalculator $costs,
        private readonly LowCreditNotificationService $lowCreditNotifications,
        private readonly BillingOwnerService $billingOwners,
    ) {}

    public function meteringEnabled(): bool
    {
        return (bool) config('sellora.billing.credit_metering_enabled', false);
    }

    public function enforcementEnabled(): bool
    {
        return (bool) config('sellora.billing.credit_metering_enforcement', false);
    }

    /**
     * Whether the credit pool can pay for one more AI call right now. Reserves nothing.
     *
     * @param  array<string, mixed>  $balance  from CreditAccountService::balance()
     * @return array{allowed: bool, code: string, reason: string|null, customer_message: string|null}
     */
    public function checkNextCall(array $balance, ?DateTimeInterface $at = null): array
    {
        $estimate = $this->costs->estimateDefaultCall($at);

        if (! $estimate['ok'] || $estimate['amount_lkr'] === null) {
            return [
                'allowed' => false,
                'code' => 'unsafe_reservation_estimate',
                'reason' => 'AI prices are not configured ('.($estimate['reason'] ?? 'unknown').').',
                'customer_message' => 'Automated AI replies are paused until AI pricing configuration is complete.',
            ];
        }

        if (Money::compare($balance['spendable'], $estimate['amount_lkr']) < 0) {
            return [
                'allowed' => false,
                'code' => 'insufficient_credits',
                'reason' => 'Not enough spendable AI credits for another reply.',
                'customer_message' => 'Automated AI replies are paused due to insufficient AI credits. Conversation history is preserved.',
            ];
        }

        return ['allowed' => true, 'code' => 'ok', 'reason' => null, 'customer_message' => null];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{
     *     allowed: bool,
     *     code: string,
     *     reason: string|null,
     *     customer_message: string|null,
     *     reservation: ?BillingCreditReservation,
     *     reservation_amount: ?string
     * }
     */
    public function beginAttempt(
        Business $business,
        string $idempotencyKey,
        string $provider,
        ?string $model,
        AiUsageModality $modality = AiUsageModality::Text,
        array $options = [],
    ): array {
        if (! $this->meteringEnabled()) {
            return [
                'allowed' => true,
                'code' => 'metering_disabled',
                'reason' => null,
                'customer_message' => null,
                'reservation' => null,
                'reservation_amount' => null,
            ];
        }

        $subscription = $this->subscriptions->evaluateEligibility($business);
        if (! $subscription['eligible']) {
            return [
                'allowed' => ! $this->enforcementEnabled(),
                'code' => $subscription['code'],
                'reason' => $subscription['reason'],
                'customer_message' => 'Automated AI replies are paused because this business is not currently eligible for AI processing.',
                'reservation' => null,
                'reservation_amount' => null,
            ];
        }

        $imageUnits = (int) ($options['image_units'] ?? 0);
        $audioUnits = (int) ($options['audio_units'] ?? 0);
        $estimate = $this->costs->estimateReservation($provider, $model, $imageUnits, $audioUnits);

        if (! $estimate['ok'] || $estimate['amount_lkr'] === null) {
            // Cannot safely bound spend without rate/FX/reservation ceilings.
            return [
                'allowed' => ! $this->enforcementEnabled(),
                'code' => 'unsafe_reservation_estimate',
                'reason' => $estimate['reason'] ?? 'Cannot establish a safe credit reservation.',
                'customer_message' => 'Automated AI replies are paused until AI pricing configuration is complete.',
                'reservation' => null,
                'reservation_amount' => null,
            ];
        }

        $balance = $this->credits->balance($business, subscriptionEligible: true);
        if (Money::compare($balance['spendable'], $estimate['amount_lkr']) < 0) {
            return [
                'allowed' => ! $this->enforcementEnabled(),
                'code' => 'insufficient_credits',
                'reason' => 'Spendable credits are insufficient for the safe reservation estimate.',
                'customer_message' => 'Automated AI replies are paused due to insufficient AI credits. Top up when payment is available, or contact FeederDigital support.',
                'reservation' => null,
                'reservation_amount' => $estimate['amount_lkr'],
            ];
        }

        try {
            $reservation = $this->credits->reserve(
                business: $business,
                amount: $estimate['amount_lkr'],
                idempotencyKey: 'reserve:'.$idempotencyKey,
                provider: $provider,
                model: $model,
                modality: $modality->value,
                metadata: [
                    'estimate_reason' => 'safe_reservation_ceiling',
                ],
            );
        } catch (BillingException $e) {
            return [
                'allowed' => ! $this->enforcementEnabled(),
                'code' => 'insufficient_credits',
                'reason' => $e->getMessage(),
                'customer_message' => 'Automated AI replies are paused due to insufficient AI credits.',
                'reservation' => null,
                'reservation_amount' => $estimate['amount_lkr'],
            ];
        }

        return [
            'allowed' => true,
            'code' => 'ok',
            'reason' => null,
            'customer_message' => null,
            'reservation' => $reservation,
            'reservation_amount' => $estimate['amount_lkr'],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function completeSuccessfulAttempt(
        Business $business,
        string $idempotencyKey,
        AiGatewayResult $result,
        ?BillingCreditReservation $reservation,
        AiUsageModality $modality = AiUsageModality::Text,
        array $context = [],
    ): AiProviderUsageAttempt {
        return $this->finalizeAttempt(
            business: $business,
            idempotencyKey: $idempotencyKey,
            provider: $result->provider,
            model: $result->model,
            outcome: AiRequestOutcome::Success->value,
            usage: $result->usage,
            reservation: $reservation,
            modality: $modality,
            billableToCustomer: true,
            attemptCount: $result->attemptCount,
            providerRequestId: $result->providerRequestId,
            context: $context,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function completeFailedAttempt(
        Business $business,
        string $idempotencyKey,
        string $provider,
        ?string $model,
        string $outcome,
        ?AiTokenUsage $usage,
        ?BillingCreditReservation $reservation,
        AiUsageModality $modality = AiUsageModality::Text,
        int $attemptCount = 1,
        ?string $providerRequestId = null,
        array $context = [],
    ): AiProviderUsageAttempt {
        return $this->finalizeAttempt(
            business: $business,
            idempotencyKey: $idempotencyKey,
            provider: $provider,
            model: $model,
            outcome: $outcome,
            usage: $usage ?? AiTokenUsage::unavailable(),
            reservation: $reservation,
            modality: $modality,
            billableToCustomer: false,
            attemptCount: $attemptCount,
            providerRequestId: $providerRequestId,
            context: $context,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function finalizeAttempt(
        Business $business,
        string $idempotencyKey,
        string $provider,
        ?string $model,
        string $outcome,
        AiTokenUsage $usage,
        ?BillingCreditReservation $reservation,
        AiUsageModality $modality,
        bool $billableToCustomer,
        int $attemptCount,
        ?string $providerRequestId,
        array $context,
    ): AiProviderUsageAttempt {
        $existing = AiProviderUsageAttempt::query()
            ->where('business_id', $business->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $usagePayload = [
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'thinking_tokens' => $context['thinking_tokens'] ?? $usage->thinkingTokens,
            'audio_input_tokens' => $usage->audioInputTokens,
            'image_units' => $context['image_units'] ?? null,
            'audio_units' => $context['audio_units'] ?? null,
            'token_usage_source' => $usage->source->value,
        ];

        $calc = $this->costs->calculate($provider, $model, $usagePayload);
        if ($calc['incomplete_reason'] === 'missing_rate_card' && $reservation?->model !== null && $reservation->model !== $model) {
            // The provider may answer with a dated alias of the model we requested and priced.
            $calc = $this->costs->calculate($provider, $reservation->model, $usagePayload);
        }
        $owner = $this->billingOwners->resolveForBusiness($business);
        $platformConnectionId = isset($context['platform_connection_id'])
            ? (int) $context['platform_connection_id']
            : null;
        if ($platformConnectionId !== null && $platformConnectionId <= 0) {
            $platformConnectionId = null;
        }

        try {
            $attempt = DB::transaction(function () use (
                $business,
                $idempotencyKey,
                $provider,
                $model,
                $outcome,
                $usage,
                $usagePayload,
                $reservation,
                $modality,
                $billableToCustomer,
                $attemptCount,
                $providerRequestId,
                $context,
                $calc,
                $owner,
                $platformConnectionId,
            ): AiProviderUsageAttempt {
                $existing = AiProviderUsageAttempt::query()
                    ->where('business_id', $business->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }

                $customerDebit = null;
                $creditShortfall = null;
                $reservationId = $reservation?->id;

                if ($reservation !== null) {
                    if (
                        $billableToCustomer
                        && $calc['provider_cost_status'] === ProviderCostStatus::Estimated
                        && $calc['customer_credit_debit_lkr'] !== null
                    ) {
                        $debit = $calc['customer_credit_debit_lkr'];
                        $held = Money::of($reservation->reserved_amount, 'Reserved credits');
                        if (Money::compare($debit, $held) > 0) {
                            // Charge the real cost, but never more than the pool still has.
                            $held = Money::of(
                                $this->credits->extendReservation($business, $reservation, Money::subtract($debit, $held))->reserved_amount,
                                'Reserved credits',
                            );
                            if (Money::compare($debit, $held) > 0) {
                                $creditShortfall = Money::subtract($debit, $held);
                                $debit = $held;
                            }
                        }

                        $settled = $this->credits->settle(
                            $business,
                            $reservation,
                            $debit,
                            'settle:'.$idempotencyKey,
                        );
                        if ($settled->status === CreditReservationStatus::Settled) {
                            $customerDebit = $debit;
                        } else {
                            // Reservation was expired by stale cleanup before settlement; no debit was posted.
                            $calc['provider_cost_status'] = ProviderCostStatus::Incomplete;
                            $calc['incomplete_reason'] = 'reservation_not_open_at_settlement';
                        }
                    } else {
                        $this->credits->releaseAll(
                            $business,
                            $reservation,
                            'release:'.$idempotencyKey,
                            $billableToCustomer
                                ? 'Released because cost calculation was incomplete'
                                : 'Released because attempt was not customer-billable',
                        );
                    }
                }

                $attempt = AiProviderUsageAttempt::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'platform_connection_id' => $platformConnectionId,
                    'idempotency_key' => $idempotencyKey,
                    'conversation_id' => $context['conversation_id'] ?? null,
                    'source_message_id' => $context['source_message_id'] ?? null,
                    'provider' => $provider,
                    'model' => $model,
                    'modality' => $modality,
                    'outcome' => $outcome,
                    'billable_to_customer' => $customerDebit !== null,
                    'token_usage_source' => $usage->source->value,
                    'input_tokens' => $usage->inputTokens,
                    'output_tokens' => $usage->outputTokens,
                    'thinking_tokens' => $usagePayload['thinking_tokens'],
                    'total_tokens' => $usage->totalTokens,
                    'image_units' => $usagePayload['image_units'],
                    'audio_units' => $usagePayload['audio_units'],
                    'rate_card_version' => $calc['rate_card']?->version,
                    'fx_rate_version' => $calc['fx_rule']?->version,
                    'credit_conversion_version' => $calc['credit_conversion_version'],
                    'credit_conversion_multiplier' => $calc['credit_conversion_multiplier'],
                    'provider_cost_currency' => $calc['provider_cost_currency'],
                    'estimated_provider_cost' => $calc['estimated_provider_cost'],
                    'estimated_provider_cost_lkr' => $calc['estimated_provider_cost_lkr'],
                    'reconciled_provider_cost_lkr' => null,
                    'provider_cost_status' => $calc['provider_cost_status'],
                    'customer_credit_debit_lkr' => $customerDebit,
                    'reservation_id' => $reservationId,
                    'attempt_count' => $attemptCount,
                    'provider_request_id' => $providerRequestId,
                    'diagnostic_metadata' => $this->sanitize([
                        'incomplete_reason' => $calc['incomplete_reason'],
                        'credit_shortfall_lkr' => $creditShortfall,
                        'gateway_request_id' => $context['gateway_request_id'] ?? null,
                    ]),
                    'occurred_at' => now()->utc(),
                ]);

                $this->bumpDailySummary($business, $owner, $attempt);

                return $attempt;
            });

            // After the charge is saved, so a failed warning cannot undo it.
            $this->lowCreditNotifications->notifyQuietly($business);

            return $attempt;
        } catch (UniqueConstraintViolationException) {
            $replay = AiProviderUsageAttempt::query()
                ->where('business_id', $business->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($replay !== null) {
                return $replay;
            }

            throw new BillingException('Provider usage attempt unique constraint violated but row was not found.');
        } catch (Throwable $e) {
            Log::warning('billing.credit_metering.finalize_failed', [
                'business_id' => $business->id,
                'idempotency_key' => $idempotencyKey,
                'error_class' => class_basename($e),
            ]);

            throw $e;
        }
    }

    private function bumpDailySummary(
        Business $business,
        BillingOwner $owner,
        AiProviderUsageAttempt $attempt,
    ): void {
        $date = CarbonImmutable::instance($attempt->occurred_at)
            ->timezone('Asia/Colombo')
            ->toDateString();

        $summary = BillingReportingDailySummary::query()
            ->where('business_id', $business->id)
            ->whereDate('summary_date', $date)
            ->lockForUpdate()
            ->first();

        if ($summary === null) {
            try {
                $summary = BillingReportingDailySummary::query()->create([
                    'business_id' => $business->id,
                    'billing_owner_id' => $owner->id,
                    'summary_date' => $date,
                    'currency' => 'LKR',
                    'ai_request_count' => 0,
                    'text_request_count' => 0,
                    'image_request_count' => 0,
                    'audio_request_count' => 0,
                    'customer_credit_debits' => Money::zero(),
                    'estimated_provider_cost_lkr' => Money::zero(),
                    'reconciled_provider_cost_lkr' => Money::zero(),
                    'incomplete_cost_count' => 0,
                ]);
            } catch (UniqueConstraintViolationException) {
                $summary = BillingReportingDailySummary::query()
                    ->where('business_id', $business->id)
                    ->whereDate('summary_date', $date)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
        }

        $summary->ai_request_count = (int) $summary->ai_request_count + 1;
        match ($attempt->modality) {
            AiUsageModality::Image => $summary->image_request_count = (int) $summary->image_request_count + 1,
            AiUsageModality::Audio => $summary->audio_request_count = (int) $summary->audio_request_count + 1,
            AiUsageModality::Multimodal => $summary->image_request_count = (int) $summary->image_request_count + 1,
            default => $summary->text_request_count = (int) $summary->text_request_count + 1,
        };

        if ($attempt->customer_credit_debit_lkr !== null) {
            $summary->customer_credit_debits = Money::add(
                Money::of($summary->customer_credit_debits ?? '0', 'Daily credit debits'),
                Money::of($attempt->customer_credit_debit_lkr, 'Attempt credit debit'),
            );
        }

        if ($attempt->estimated_provider_cost_lkr !== null) {
            $summary->estimated_provider_cost_lkr = Money::add(
                Money::of($summary->estimated_provider_cost_lkr ?? '0', 'Daily provider cost'),
                Money::of($attempt->estimated_provider_cost_lkr, 'Attempt provider cost'),
            );
        }

        if ($attempt->provider_cost_status === ProviderCostStatus::Incomplete) {
            $summary->incomplete_cost_count = (int) $summary->incomplete_cost_count + 1;
        }

        $summary->save();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitize(array $data): array
    {
        $blocked = ['token', 'api_key', 'secret', 'authorization', 'password', 'content', 'prompt'];
        $clean = [];
        foreach ($data as $key => $value) {
            $normalized = strtolower((string) $key);
            foreach ($blocked as $needle) {
                if (str_contains($normalized, $needle)) {
                    continue 2;
                }
            }
            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
