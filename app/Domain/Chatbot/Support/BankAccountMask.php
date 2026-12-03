<?php

namespace App\Domain\Chatbot\Support;

/**
 * Masks bank account numbers for logs, metadata and diagnostics.
 *
 * Full account numbers may only appear in customer-facing bank-transfer replies
 * and the owner-editable knowledge form — never in structured logs.
 */
final class BankAccountMask
{
    public static function mask(mixed $accountNumber): ?string
    {
        if (! is_string($accountNumber) && ! is_numeric($accountNumber)) {
            return null;
        }

        $value = trim((string) $accountNumber);

        if ($value === '') {
            return null;
        }

        $length = mb_strlen($value);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4).mb_substr($value, -4);
    }
}
