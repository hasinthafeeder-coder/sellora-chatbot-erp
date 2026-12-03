<?php

namespace App\Domain\Payments\Enums;

enum OrderPaymentMethod: string
{
    case Cod = 'cod';
    case BankTransfer = 'bank_transfer';
    case Other = 'other';

    /**
     * Normalise the free-text `orders.payment_method` note (COD→cod,
     * bank*→bank_transfer, anything else→other).
     */
    public static function normalize(?string $raw): self
    {
        $value = strtolower(trim((string) $raw));
        $compact = preg_replace('/[^a-z]/', '', $value) ?? '';

        if ($compact === 'cod' || str_contains($compact, 'cashondelivery')) {
            return self::Cod;
        }

        if (str_starts_with($compact, 'bank')) {
            return self::BankTransfer;
        }

        return self::Other;
    }

    public function label(): string
    {
        return match ($this) {
            self::Cod => 'Cash on delivery',
            self::BankTransfer => 'Bank transfer',
            self::Other => 'Other',
        };
    }
}
