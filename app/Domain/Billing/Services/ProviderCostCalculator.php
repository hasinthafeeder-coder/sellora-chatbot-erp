<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\ProviderCostStatus;
use App\Domain\Billing\Models\AiModelRateCard;
use App\Domain\Billing\Models\BillingFxRateRule;
use App\Domain\Orders\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Estimates provider cost and customer credit debit from measured usage.
 *
 * Never invents missing rate cards or FX rules. Incomplete when configuration is absent.
 * Rounding: exact intermediates; each returned amount is rounded half-up to
 * DECIMAL(12,2) once, at the output/persistence boundary.
 */
class ProviderCostCalculator
{
    public function __construct(
        private readonly ModelRateCardService $rateCards,
        private readonly FxRateService $fxRates,
    ) {}

    /**
     * @param  array{
     *     input_tokens?: int|null,
     *     output_tokens?: int|null,
     *     thinking_tokens?: int|null,
     *     image_units?: int|null,
     *     audio_units?: int|null,
     *     audio_input_tokens?: int|null,
     *     token_usage_source?: string|null
     * }  $usage
     * @return array{
     *     provider_cost_status: ProviderCostStatus,
     *     rate_card: ?AiModelRateCard,
     *     fx_rule: ?BillingFxRateRule,
     *     estimated_provider_cost: ?string,
     *     provider_cost_currency: ?string,
     *     estimated_provider_cost_lkr: ?string,
     *     customer_credit_debit_lkr: ?string,
     *     credit_conversion_multiplier: string,
     *     credit_conversion_version: string,
     *     incomplete_reason: ?string
     * }
     */
    public function calculate(
        string $provider,
        ?string $model,
        array $usage,
        ?DateTimeInterface $at = null,
    ): array {
        $multiplier = (string) config('sellora.billing.credit_conversion_multiplier', '2.2');
        $conversionVersion = (string) config('sellora.billing.credit_conversion_version', 'credit_conversion_v1');
        $at = $at ?? now();

        $base = [
            'provider_cost_status' => ProviderCostStatus::Incomplete,
            'rate_card' => null,
            'fx_rule' => null,
            'estimated_provider_cost' => null,
            'provider_cost_currency' => null,
            'estimated_provider_cost_lkr' => null,
            'customer_credit_debit_lkr' => null,
            'credit_conversion_multiplier' => $multiplier,
            'credit_conversion_version' => $conversionVersion,
            'incomplete_reason' => null,
        ];

        if ($model === null || trim($model) === '') {
            $base['incomplete_reason'] = 'missing_model';

            return $base;
        }

        $hasAnyMeasurement = $this->hasAnyMeasurement($usage);
        if (! $hasAnyMeasurement) {
            $base['incomplete_reason'] = 'missing_usage_measurements';

            return $base;
        }

        $rateCard = $this->rateCards->resolveActive($provider, $model, $at);
        if ($rateCard === null) {
            $base['incomplete_reason'] = 'missing_rate_card';

            return $base;
        }

        try {
            $providerCost = $this->sumProviderCost($rateCard, $usage);
        } catch (InvalidArgumentException $e) {
            $base['incomplete_reason'] = $e->getMessage();
            $base['rate_card'] = $rateCard;

            return $base;
        }

        $base['rate_card'] = $rateCard;
        $base['estimated_provider_cost'] = $this->roundMoney($providerCost);
        $base['provider_cost_currency'] = strtoupper((string) $rateCard->currency);

        if ($base['provider_cost_currency'] === 'LKR') {
            $lkr = $providerCost;
            $fx = null;
        } else {
            $fx = $this->fxRates->resolveActive($base['provider_cost_currency'], 'LKR', $at);
            if ($fx === null) {
                $base['incomplete_reason'] = 'missing_fx_rule';

                return $base;
            }

            $lkr = $providerCost->multipliedBy($this->nonNegativeDecimal((string) $fx->rate, 'Provider cost FX'));
        }

        $debit = $lkr->multipliedBy($this->nonNegativeDecimal($multiplier, 'Customer credit debit'));

        return [
            'provider_cost_status' => ProviderCostStatus::Estimated,
            'rate_card' => $rateCard,
            'fx_rule' => $fx,
            'estimated_provider_cost' => $this->roundMoney($providerCost),
            'provider_cost_currency' => $base['provider_cost_currency'],
            'estimated_provider_cost_lkr' => $this->roundMoney($lkr),
            'customer_credit_debit_lkr' => $this->roundMoney($debit),
            'credit_conversion_multiplier' => $multiplier,
            'credit_conversion_version' => $conversionVersion,
            'incomplete_reason' => null,
        ];
    }

    /**
     * Reservation needed for one text call with the configured default model.
     *
     * @return array{ok: bool, amount_lkr: ?string, reason: ?string, rate_card: ?AiModelRateCard, fx_rule: ?BillingFxRateRule}
     */
    public function estimateDefaultCall(?DateTimeInterface $at = null): array
    {
        return $this->estimateReservation(
            (string) config('ai.default', 'gemini'),
            (string) config('ai.gemini.model'),
            at: $at,
        );
    }

    /**
     * Safe pre-call reservation estimate from rate-card reservation ceilings.
     *
     * @return array{ok: bool, amount_lkr: ?string, reason: ?string, rate_card: ?AiModelRateCard, fx_rule: ?BillingFxRateRule}
     */
    public function estimateReservation(
        string $provider,
        ?string $model,
        int $imageUnits = 0,
        int $audioUnits = 0,
        ?DateTimeInterface $at = null,
    ): array {
        $at = $at ?? now();
        if ($model === null || trim($model) === '') {
            return ['ok' => false, 'amount_lkr' => null, 'reason' => 'missing_model', 'rate_card' => null, 'fx_rule' => null];
        }

        $rateCard = $this->rateCards->resolveActive($provider, $model, $at);
        if ($rateCard === null) {
            return ['ok' => false, 'amount_lkr' => null, 'reason' => 'missing_rate_card', 'rate_card' => null, 'fx_rule' => null];
        }

        $inputTokens = (int) ($rateCard->safe_reservation_input_tokens ?? 0);
        $outputTokens = (int) ($rateCard->safe_reservation_output_tokens ?? 0);
        if ($inputTokens < 1 && $outputTokens < 1 && $imageUnits < 1 && $audioUnits < 1) {
            return [
                'ok' => false,
                'amount_lkr' => null,
                'reason' => 'missing_safe_reservation_limits',
                'rate_card' => $rateCard,
                'fx_rule' => null,
            ];
        }

        $calc = $this->calculate($provider, $model, [
            'input_tokens' => $inputTokens > 0 ? $inputTokens : null,
            'output_tokens' => $outputTokens > 0 ? $outputTokens : null,
            'image_units' => $imageUnits > 0 ? $imageUnits : null,
            'audio_units' => $audioUnits > 0 ? $audioUnits : null,
            'token_usage_source' => 'reservation_estimate',
        ], $at);

        if ($calc['provider_cost_status'] !== ProviderCostStatus::Estimated
            || $calc['customer_credit_debit_lkr'] === null
        ) {
            return [
                'ok' => false,
                'amount_lkr' => null,
                'reason' => $calc['incomplete_reason'] ?? 'incomplete_reservation_estimate',
                'rate_card' => $rateCard,
                'fx_rule' => $calc['fx_rule'],
            ];
        }

        $amount = $calc['customer_credit_debit_lkr'];
        if ($amount === null || Money::compare($amount, Money::zero()) <= 0) {
            // Rounded-to-zero estimates are unsafe for reservation accounting.
            return [
                'ok' => false,
                'amount_lkr' => null,
                'reason' => 'reservation_estimate_rounded_to_zero',
                'rate_card' => $rateCard,
                'fx_rule' => $calc['fx_rule'],
            ];
        }

        return [
            'ok' => true,
            'amount_lkr' => $amount,
            'reason' => null,
            'rate_card' => $rateCard,
            'fx_rule' => $calc['fx_rule'],
        ];
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function hasAnyMeasurement(array $usage): bool
    {
        foreach (['input_tokens', 'output_tokens', 'thinking_tokens', 'image_units', 'audio_units'] as $key) {
            if (isset($usage[$key]) && is_numeric($usage[$key]) && (int) $usage[$key] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Exact (unrounded) provider cost in the rate card currency.
     *
     * @param  array<string, mixed>  $usage
     */
    private function sumProviderCost(AiModelRateCard $rateCard, array $usage): BigDecimal
    {
        $total = BigDecimal::zero();

        $parts = [
            'input_tokens' => 'input_token_rate',
            'output_tokens' => 'output_token_rate',
            'thinking_tokens' => 'thinking_token_rate',
            'image_units' => 'image_unit_rate',
            'audio_units' => 'audio_unit_rate',
        ];

        foreach ($parts as $usageKey => $rateKey) {
            $units = isset($usage[$usageKey]) && is_numeric($usage[$usageKey]) ? (int) $usage[$usageKey] : 0;
            if ($units <= 0) {
                continue;
            }

            $rate = $rateCard->{$rateKey};
            if ($usageKey === 'thinking_tokens' && ($rate === null || $rate === '')) {
                // Providers bill thinking as output; without this the whole call would be free.
                $rate = $rateCard->output_token_rate;
            }
            if ($rate === null || $rate === '') {
                throw new InvalidArgumentException("missing_rate_for_{$usageKey}");
            }

            $total = $total->plus(
                BigDecimal::of((string) $rate)->multipliedBy($units)
            );
        }

        // Audio tokens are part of input_tokens but some models price them differently.
        $audioRate = $rateCard->metadata['audio_input_token_rate'] ?? null;
        $audioTokens = min((int) ($usage['input_tokens'] ?? 0), (int) ($usage['audio_input_tokens'] ?? 0));
        if ($audioRate !== null && $audioTokens > 0) {
            $total = $total->plus(
                BigDecimal::of((string) $audioRate)
                    ->minus((string) $rateCard->input_token_rate)
                    ->multipliedBy($audioTokens)
            );
        }

        return $total;
    }

    private function nonNegativeDecimal(string $value, string $label): BigDecimal
    {
        try {
            $decimal = BigDecimal::of($value);
        } catch (MathException) {
            throw new InvalidArgumentException("{$label} multiplier must be a valid decimal.");
        }

        if ($decimal->isNegative()) {
            throw new InvalidArgumentException("{$label} multiplier cannot be negative.");
        }

        return $decimal;
    }

    private function roundMoney(BigDecimal $value): string
    {
        return (string) $value->toScale(Money::SCALE, RoundingMode::HalfUp);
    }
}
