<?php

namespace App\Support;

/**
 * Shared helpers that do not belong to a specific domain.
 */
final class Arr
{
    /**
     * @param  array<string, mixed>  $array
     */
    public static function string(array $array, string $key, string $default = ''): string
    {
        $value = $array[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }
}
