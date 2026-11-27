<?php

namespace App\Domain\Inventory\Support;

/**
 * Allows the inventory domain to update product_variants.stock_quantity.
 * All other writers are rejected by ProductVariant model guards.
 */
final class ProductVariantStockMutator
{
    private static int $depth = 0;

    public static function isAllowed(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
        }
    }
}
