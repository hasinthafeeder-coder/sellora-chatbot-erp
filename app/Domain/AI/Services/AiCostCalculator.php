<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Data\AiTokenUsage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Internal USD cost of one AI call from provider-reported tokens and config/ai_pricing.php.
 *
 * Returns null when the cost cannot be known (no usage or no price). Never a
 * customer charge: tenant credit billing uses ProviderCostCalculator.
 */
class AiCostCalculator
{
    public const SCALE = 10;

    public function priceVersion(): string
    {
        return (string) config('ai_pricing.version', 'unversioned');
    }

    public function hasPriceFor(string $model): bool
    {
        return $this->pricesFor($model, null) !== null;
    }

    /**
     * @param  bool  $sentAudio  Whether the request contained audio. If the provider did not
     *                           report audio tokens and audio is priced differently, cost is unknown.
     */
    public function costUsd(
        ?string $model,
        AiTokenUsage $usage,
        bool $sentAudio = false,
        ?DateTimeInterface $at = null,
    ): ?string {
        if ($model === null || $usage->inputTokens === null || $usage->outputTokens === null) {
            return null;
        }

        $prices = $this->pricesFor($model, $at);
        if ($prices === null) {
            return null;
        }

        if ($sentAudio
            && $usage->audioInputTokens === null
            && ! BigDecimal::of($prices['input'])->isEqualTo($prices['audio_input'])
        ) {
            return null;
        }

        // Reported input includes cached and audio tokens, so split it without double counting.
        $input = $usage->inputTokens;
        $audio = min($input, $usage->audioInputTokens ?? 0);
        $cached = min($input, $usage->cachedInputTokens ?? 0);
        $cachedAudio = min($audio, $cached, $usage->cachedAudioInputTokens ?? 0);
        $cachedOther = min($input - $audio, $cached - $cachedAudio);

        $total = BigDecimal::of($prices['input'])->multipliedBy($input - $audio - $cachedOther)
            ->plus(BigDecimal::of($prices['audio_input'])->multipliedBy($audio - $cachedAudio))
            ->plus(BigDecimal::of($prices['cached_input'])->multipliedBy($cachedOther))
            ->plus(BigDecimal::of($prices['cached_audio_input'])->multipliedBy($cachedAudio))
            ->plus(BigDecimal::of($prices['output'])->multipliedBy(
                $usage->outputTokens + ($usage->thinkingTokens ?? 0)
            ));

        return (string) $total->dividedBy(1_000_000, self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * @return array{input: string, audio_input: string, cached_input: string, cached_audio_input: string, output: string}|null
     */
    private function pricesFor(string $model, ?DateTimeInterface $at): ?array
    {
        // Model ids contain dots, so config dot-notation cannot address them.
        $row = ((array) config('ai_pricing.models', []))[$model] ?? null;
        if (! is_array($row)) {
            return null;
        }

        $changes = (array) ($row['changes'] ?? []);
        unset($row['changes']);
        ksort($changes);

        $at = CarbonImmutable::instance($at ?? now());
        foreach ($changes as $from => $prices) {
            if ($at->greaterThanOrEqualTo(CarbonImmutable::parse((string) $from, 'UTC'))) {
                $row = array_merge($row, (array) $prices);
            }
        }

        if (! isset($row['input'], $row['output'])) {
            return null;
        }

        $input = (string) $row['input'];
        $audioInput = (string) ($row['audio_input'] ?? $input);

        return [
            'input' => $input,
            'audio_input' => $audioInput,
            // Without a cache price, charge the full rate rather than under-report.
            'cached_input' => (string) ($row['cached_input'] ?? $input),
            'cached_audio_input' => (string) ($row['cached_audio_input'] ?? $audioInput),
            'output' => (string) $row['output'],
        ];
    }
}
