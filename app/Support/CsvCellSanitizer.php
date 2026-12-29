<?php

namespace App\Support;

/**
 * Neutralizes spreadsheet formula injection in exported CSV cells.
 *
 * Cells whose first significant character could start a formula (= + - @, their
 * full-width forms, or a leading tab/CR/LF/control character) are prefixed with
 * a single quote. Digit-only values (signed amounts, +-prefixed phone numbers)
 * are left intact so exports stay usable.
 */
final class CsvCellSanitizer
{
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\u{FF1D}", "\u{FF0B}", "\u{FF0D}", "\u{FF20}"];

    public static function sanitize(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $cell = (string) $value;
        if ($cell === '') {
            return $cell;
        }

        if (preg_match('/^[\x00-\x1F]/', $cell) === 1) {
            return "'".$cell;
        }

        // Digits-only values (amounts, "+94 77 123-4567") cannot express a function or reference.
        if (preg_match('/^[+-]?\d[\d ().-]*$/', $cell) === 1) {
            return $cell;
        }

        $trimmed = ltrim($cell, " \u{00A0}");
        foreach (self::FORMULA_PREFIXES as $prefix) {
            if (str_starts_with($trimmed, $prefix)) {
                return "'".$cell;
            }
        }

        return $cell;
    }

    /**
     * @param  iterable<mixed>  $row
     * @return list<string>
     */
    public static function row(iterable $row): array
    {
        $clean = [];
        foreach ($row as $value) {
            $clean[] = self::sanitize($value);
        }

        return $clean;
    }
}
