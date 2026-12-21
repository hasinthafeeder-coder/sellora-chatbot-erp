<?php

namespace App\Domain\Orders\Support;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Fixed-precision monetary helpers for DECIMAL(12,2) order totals.
 *
 * Uses Brick\Math (already present via Laravel) — never binary floats.
 */
final class Money
{
    public const SCALE = 2;

    public static function of(mixed $value, string $label = 'Amount'): string
    {
        if ($value === null || $value === '') {
            throw new InvalidArgumentException("{$label} must be a valid amount.");
        }

        try {
            $amount = BigDecimal::of((string) $value)->toScale(self::SCALE, RoundingMode::HalfUp);
        } catch (MathException) {
            throw new InvalidArgumentException("{$label} must be a valid amount.");
        }

        if ($amount->isNegative()) {
            throw new InvalidArgumentException("{$label} cannot be negative.");
        }

        return (string) $amount;
    }

    public static function multiply(string $unitAmount, int $quantity): string
    {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Quantity must be a positive integer.');
        }

        return (string) BigDecimal::of($unitAmount)
            ->multipliedBy($quantity)
            ->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Multiply a money amount by a decimal factor (e.g. FX rate or 2.2× credit multiplier).
     *
     * Rounding: half-up to DECIMAL(12,2) — platform billing convention.
     */
    public static function multiplyDecimal(string $amount, string $multiplier, string $label = 'Amount'): string
    {
        $normalized = self::of($amount, $label);

        try {
            $factor = BigDecimal::of((string) $multiplier);
        } catch (MathException) {
            throw new InvalidArgumentException("{$label} multiplier must be a valid decimal.");
        }

        if ($factor->isNegative()) {
            throw new InvalidArgumentException("{$label} multiplier cannot be negative.");
        }

        return (string) BigDecimal::of($normalized)
            ->multipliedBy($factor)
            ->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public static function add(string $left, string $right): string
    {
        return (string) BigDecimal::of($left)
            ->plus(BigDecimal::of($right))
            ->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * `$left - $right`, which may be negative (e.g. over-payment checks).
     */
    public static function subtract(string $left, string $right): string
    {
        return (string) BigDecimal::of($left)
            ->minus(BigDecimal::of($right))
            ->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * @return int -1, 0 or 1
     */
    public static function compare(string $left, string $right): int
    {
        return BigDecimal::of($left)->compareTo(BigDecimal::of($right));
    }

    public static function zero(): string
    {
        return '0.00';
    }
}
