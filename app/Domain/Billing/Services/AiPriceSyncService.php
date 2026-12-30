<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\AiModelRateCard;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Loads config/ai_pricing.php and the USD→LKR rate into the versioned billing tables.
 *
 * Safe to repeat. Existing cards are never rewritten, so past charges stay explainable:
 * a changed price needs a new `version` in config/ai_pricing.php.
 */
class AiPriceSyncService
{
    private const PROVIDER = 'gemini';

    private const SOURCE = 'config/ai_pricing.php';

    private const RATE_KEYS = ['input_token_rate', 'output_token_rate', 'thinking_token_rate', 'image_unit_rate', 'audio_unit_rate'];

    public function __construct(
        private readonly ModelRateCardService $rateCards,
        private readonly FxRateService $fxRates,
        private readonly ProviderCostCalculator $costs,
    ) {}

    /**
     * @return array{cards_created: list<string>, cards_retired: list<string>, fx_created: bool, fx_rate: string}
     */
    public function sync(?string $usdToLkr = null): array
    {
        return DB::transaction(function () use ($usdToLkr): array {
            $now = CarbonImmutable::now()->utc();
            $created = [];
            $retired = [];

            foreach ((array) config('ai_pricing.models', []) as $model => $prices) {
                $result = $this->syncModel((string) $model, $prices, $now);
                array_push($created, ...$result['created']);
                array_push($retired, ...$result['retired']);
            }

            return ['cards_created' => $created, 'cards_retired' => $retired] + $this->syncFx($usdToLkr, $now);
        });
    }

    /**
     * Whether the configured default model can be priced right now.
     *
     * @return array{ok: bool, model: string, amount_lkr: ?string, reason: ?string}
     */
    public function check(): array
    {
        $estimate = $this->costs->estimateDefaultCall();

        return [
            'ok' => $estimate['ok'],
            'model' => (string) config('ai.gemini.model'),
            'amount_lkr' => $estimate['amount_lkr'],
            'reason' => $estimate['reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $prices
     * @return array{created: list<string>, retired: list<string>}
     */
    private function syncModel(string $model, array $prices, CarbonImmutable $now): array
    {
        $version = trim((string) config('ai_pricing.version'));
        $changes = (array) ($prices['changes'] ?? []);
        ksort($changes);

        // Oldest first: the base price, then each dated change.
        $points = [['version' => $version, 'from' => null, 'prices' => $prices]];
        foreach ($changes as $date => $changed) {
            $points[] = [
                'version' => $version.'@'.$date,
                'from' => CarbonImmutable::parse((string) $date, 'UTC')->startOfDay(),
                'prices' => array_merge($prices, $changed),
            ];
        }

        $currentIndex = 0;
        foreach ($points as $index => $point) {
            if ($point['from'] !== null && $point['from']->lessThanOrEqualTo($now)) {
                $currentIndex = $index;
            }
        }

        $created = [];
        foreach ($points as $index => $point) {
            $attributes = $this->cardAttributes($model, $point['version'], $point['prices']);
            $existing = AiModelRateCard::query()
                ->where('provider', self::PROVIDER)
                ->where('model', $model)
                ->where('version', $point['version'])
                ->first();

            if ($existing !== null) {
                $this->assertUnchanged($existing, $attributes);

                continue;
            }

            if ($index < $currentIndex) {
                continue; // Already replaced by a later dated price.
            }

            $this->rateCards->createVersion($attributes + [
                'effective_from' => $index === $currentIndex ? $now : $point['from'],
            ]);
            $created[] = $model.' '.$point['version'];
        }

        $retired = $this->retireStaleFutureCards($model, array_column($points, 'version'), $now);

        $active = $this->rateCards->resolveActive(self::PROVIDER, $model, $now);
        if ($active?->version !== $points[$currentIndex]['version']) {
            throw new BillingException(
                "Rate card {$active?->version} is active for {$model} instead of {$points[$currentIndex]['version']}. Use a new version in ".self::SOURCE.'.'
            );
        }

        return ['created' => $created, 'retired' => $retired];
    }

    /**
     * @param  array<string, mixed>  $prices
     * @return array<string, mixed>
     */
    private function cardAttributes(string $model, string $version, array $prices): array
    {
        $output = $this->perToken((string) $prices['output']);

        return [
            'version' => $version,
            'provider' => self::PROVIDER,
            'model' => $model,
            'currency' => 'USD',
            'input_token_rate' => $this->perToken((string) $prices['input']),
            'output_token_rate' => $output,
            'thinking_token_rate' => $output,
            // Images and audio are billed as input tokens. A missing rate would leave them unpriced.
            'image_unit_rate' => '0',
            'audio_unit_rate' => '0',
            'safe_reservation_input_tokens' => (int) config('ai_pricing.reservation.input_tokens'),
            'safe_reservation_output_tokens' => (int) config('ai_pricing.reservation.output_tokens'),
            'metadata' => [
                'source' => self::SOURCE,
                'audio_input_token_rate' => $this->perToken((string) ($prices['audio_input'] ?? $prices['input'])),
            ],
        ];
    }

    private function perToken(string $pricePerMillion): string
    {
        return (string) BigDecimal::of($pricePerMillion)->dividedBy(1_000_000, 10, RoundingMode::HalfUp);
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function assertUnchanged(AiModelRateCard $card, array $expected): void
    {
        $same = $card->is_active
            && (int) $card->safe_reservation_input_tokens === $expected['safe_reservation_input_tokens']
            && (int) $card->safe_reservation_output_tokens === $expected['safe_reservation_output_tokens']
            && BigDecimal::of((string) ($card->metadata['audio_input_token_rate'] ?? '0'))
                ->isEqualTo($expected['metadata']['audio_input_token_rate']);

        foreach (self::RATE_KEYS as $key) {
            $same = $same && $card->{$key} !== null && BigDecimal::of((string) $card->{$key})->isEqualTo($expected[$key]);
        }

        if (! $same) {
            throw new BillingException(
                "Rate card {$card->version} for {$card->model} already exists with other values. Bump `version` in ".self::SOURCE.'.'
            );
        }
    }

    /**
     * Future prices loaded from an older config version must not take over later.
     *
     * @param  list<string>  $currentVersions
     * @return list<string>
     */
    private function retireStaleFutureCards(string $model, array $currentVersions, CarbonImmutable $now): array
    {
        $retired = [];
        $cards = AiModelRateCard::query()
            ->where('provider', self::PROVIDER)
            ->where('model', $model)
            ->where('is_active', true)
            ->where('effective_from', '>', $now)
            ->whereNotIn('version', $currentVersions)
            ->get();

        foreach ($cards as $card) {
            if (($card->metadata['source'] ?? null) !== self::SOURCE) {
                continue;
            }

            $card->is_active = false;
            $card->save();
            $retired[] = $model.' '.$card->version;
        }

        return $retired;
    }

    /**
     * @return array{fx_created: bool, fx_rate: string}
     */
    private function syncFx(?string $usdToLkr, CarbonImmutable $now): array
    {
        $active = $this->fxRates->resolveActive('USD', 'LKR', $now);

        if ($usdToLkr === null) {
            if ($active === null) {
                throw new BillingException('No USD to LKR rate is loaded yet. Pass one with --usd-lkr=.');
            }

            return ['fx_created' => false, 'fx_rate' => (string) $active->rate];
        }

        if (preg_match('/^\d{1,6}(\.\d{1,8})?$/', $usdToLkr) !== 1 || BigDecimal::of($usdToLkr)->isZero()) {
            throw new BillingException('The USD to LKR rate must be a positive number such as 300.50.');
        }

        if ($active !== null && BigDecimal::of((string) $active->rate)->isEqualTo($usdToLkr)) {
            return ['fx_created' => false, 'fx_rate' => (string) $active->rate];
        }

        $rule = $this->fxRates->createVersion([
            'version' => 'usd-lkr-'.$now->format('YmdHisv'),
            'base_currency' => 'USD',
            'quote_currency' => 'LKR',
            'rate' => $usdToLkr,
            'source' => 'sellora:sync-ai-prices',
            'effective_from' => $now,
        ]);

        return ['fx_created' => true, 'fx_rate' => (string) $rule->rate];
    }
}
