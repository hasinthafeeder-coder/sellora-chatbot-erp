<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingFxRateRule;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FxRateService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createVersion(array $attributes, ?User $actor = null): BillingFxRateRule
    {
        $version = trim((string) ($attributes['version'] ?? ''));
        $base = strtoupper(trim((string) ($attributes['base_currency'] ?? '')));
        $quote = strtoupper(trim((string) ($attributes['quote_currency'] ?? '')));
        $rate = (string) ($attributes['rate'] ?? '');

        if ($version === '' || $base === '' || $quote === '') {
            throw new InvalidArgumentException('FX version, base currency, and quote currency are required.');
        }

        try {
            $normalized = BigDecimal::of($rate);
        } catch (MathException) {
            throw new InvalidArgumentException('FX rate must be a valid decimal.');
        }

        if (! $normalized->isPositive()) {
            throw new InvalidArgumentException('FX rate must be greater than zero.');
        }

        // Preserve more precision than money scale for FX storage.
        return DB::transaction(function () use ($attributes, $actor, $version, $base, $quote, $rate) {
            return BillingFxRateRule::query()->create([
                'version' => $version,
                'base_currency' => $base,
                'quote_currency' => $quote,
                'rate' => $rate,
                'source' => $attributes['source'] ?? null,
                'is_active' => (bool) ($attributes['is_active'] ?? true),
                'effective_from' => $attributes['effective_from'] ?? now(),
                'effective_until' => $attributes['effective_until'] ?? null,
                'created_by_user_id' => $actor?->id,
                'metadata' => $attributes['metadata'] ?? null,
            ]);
        });
    }

    public function resolveActive(
        string $baseCurrency,
        string $quoteCurrency,
        ?DateTimeInterface $at = null,
    ): ?BillingFxRateRule {
        $at = CarbonImmutable::instance($at ?? now())->utc();
        $base = strtoupper($baseCurrency);
        $quote = strtoupper($quoteCurrency);

        return BillingFxRateRule::query()
            ->where('base_currency', $base)
            ->where('quote_currency', $quote)
            ->where('is_active', true)
            ->where('effective_from', '<=', $at)
            ->where(function ($q) use ($at) {
                $q->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $at);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public function requireActive(
        string $baseCurrency,
        string $quoteCurrency,
        ?DateTimeInterface $at = null,
    ): BillingFxRateRule {
        $rule = $this->resolveActive($baseCurrency, $quoteCurrency, $at);
        if ($rule === null) {
            throw new BillingException('No active FX rate rule is configured for the requested currency pair.');
        }

        return $rule;
    }
}
