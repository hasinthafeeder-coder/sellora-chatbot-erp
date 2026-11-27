<?php

namespace App\Support\Ui;

/**
 * Display-only money formatting for Blade UI.
 *
 * Formats decimal strings with grouping and fixed fraction digits without
 * converting values through binary floats. Does not calculate, round for
 * persistence, or change domain money rules.
 *
 * Limitation: if a caller already passes a PHP float, precision may already
 * have been lost upstream; this formatter only stringifies that float for
 * display and does not recover lost digits.
 */
final class MoneyFormatter
{
    /**
     * Format an amount for display: "{prefix} {grouped}.{fraction}".
     *
     * Null / empty amounts render as "{prefix}" (trimmed), matching the prior
     * component contract when the raw amount contributes nothing.
     * Malformed non-numeric amounts render as "{prefix} {raw}".
     */
    public static function format(
        mixed $amount,
        ?string $code = null,
        ?string $symbol = null,
        int $minimumFractionDigits = 2,
        int $maximumFractionDigits = 2,
    ): string {
        $prefix = trim((string) ($symbol ?? $code ?? ''));

        if ($amount === null || $amount === '') {
            return $prefix;
        }

        $decimal = self::toDecimalString($amount);

        if ($decimal === null) {
            $raw = is_scalar($amount) || $amount instanceof \Stringable
                ? (string) $amount
                : '';

            return trim($prefix.' '.$raw);
        }

        $number = self::formatDecimalString(
            $decimal,
            $minimumFractionDigits,
            $maximumFractionDigits,
        );

        return $prefix === '' ? $number : $prefix.' '.$number;
    }

    /**
     * @return non-empty-string|null Canonical signed decimal string, or null if malformed.
     */
    public static function toDecimalString(mixed $amount): ?string
    {
        if (is_int($amount)) {
            return (string) $amount;
        }

        if (is_float($amount)) {
            if (! is_finite($amount)) {
                return null;
            }

            // Float already lost precision upstream — stringify without scientific notation.
            $asString = sprintf('%.14F', $amount);
            $asString = rtrim(rtrim($asString, '0'), '.');

            return $asString === '' || $asString === '-' ? '0' : $asString;
        }

        if (! is_string($amount) && ! $amount instanceof \Stringable) {
            if (is_numeric($amount)) {
                return self::toDecimalString((string) $amount);
            }

            return null;
        }

        $trimmed = trim((string) $amount);

        if ($trimmed === '' || ! preg_match('/^-?\d+(?:\.\d+)?$/', $trimmed)) {
            return null;
        }

        return $trimmed;
    }

    public static function formatDecimalString(
        string $decimal,
        int $minimumFractionDigits = 2,
        int $maximumFractionDigits = 2,
    ): string {
        $minimumFractionDigits = max(0, $minimumFractionDigits);
        $maximumFractionDigits = max($minimumFractionDigits, $maximumFractionDigits);

        $negative = str_starts_with($decimal, '-');
        $unsigned = $negative ? substr($decimal, 1) : $decimal;

        [$wholeRaw, $fractionRaw] = array_pad(explode('.', $unsigned, 2), 2, '');
        $wholeDigits = ltrim($wholeRaw, '0');
        if ($wholeDigits === '') {
            $wholeDigits = '0';
        }

        [$wholeDigits, $fraction] = self::scaleFraction(
            $wholeDigits,
            $fractionRaw,
            $maximumFractionDigits,
        );

        if ($minimumFractionDigits === $maximumFractionDigits) {
            $fraction = str_pad($fraction, $minimumFractionDigits, '0', STR_PAD_RIGHT);
        } else {
            if (strlen($fraction) < $minimumFractionDigits) {
                $fraction = str_pad($fraction, $minimumFractionDigits, '0', STR_PAD_RIGHT);
            } else {
                $fraction = rtrim($fraction, '0');
                if (strlen($fraction) < $minimumFractionDigits) {
                    $fraction = str_pad($fraction, $minimumFractionDigits, '0', STR_PAD_RIGHT);
                }
            }
        }

        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $wholeDigits) ?? $wholeDigits;
        $sign = $negative ? '-' : '';

        if ($maximumFractionDigits === 0 && $minimumFractionDigits === 0) {
            return $sign.$grouped;
        }

        return $sign.$grouped.'.'.$fraction;
    }

    /**
     * Truncate/pad fraction to scale using half-up when shortening (display only).
     *
     * @return array{0: string, 1: string} [wholeDigits, fraction]
     */
    private static function scaleFraction(string $wholeDigits, string $fraction, int $scale): array
    {
        if ($scale <= 0) {
            $first = $fraction[0] ?? '0';
            if ($fraction !== '' && (int) $first >= 5) {
                $wholeDigits = self::incrementDigitString($wholeDigits);
            }

            return [$wholeDigits, ''];
        }

        if (strlen($fraction) <= $scale) {
            return [$wholeDigits, $fraction];
        }

        $keep = substr($fraction, 0, $scale);
        $next = (int) ($fraction[$scale] ?? '0');

        if ($next >= 5) {
            $incremented = self::incrementDigitString($keep);
            if (strlen($incremented) > $scale) {
                $wholeDigits = self::incrementDigitString($wholeDigits);
                $keep = str_repeat('0', $scale);
            } else {
                $keep = str_pad($incremented, $scale, '0', STR_PAD_LEFT);
            }
        }

        return [$wholeDigits, $keep];
    }

    private static function incrementDigitString(string $digits): string
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return '1';
        }

        $carry = 1;
        $chars = str_split(strrev($digits));

        foreach ($chars as $i => $char) {
            $sum = ((int) $char) + $carry;
            $chars[$i] = (string) ($sum % 10);
            $carry = intdiv($sum, 10);
            if ($carry === 0) {
                break;
            }
        }

        if ($carry > 0) {
            $chars[] = (string) $carry;
        }

        return strrev(implode('', $chars));
    }
}
