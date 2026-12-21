<?php

namespace App\Domain\Commerce\Enums;

enum CommerceProvider: string
{
    case Shopify = 'shopify';
    case WooCommerce = 'woocommerce';

    public function label(): string
    {
        return match ($this) {
            self::Shopify => 'Shopify',
            self::WooCommerce => 'WooCommerce',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
