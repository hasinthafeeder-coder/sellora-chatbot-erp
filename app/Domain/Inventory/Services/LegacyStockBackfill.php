<?php

namespace App\Domain\Inventory\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Products\Models\ProductVariant;

/**
 * Creates opening-balance movements for existing non-zero stock without inventing
 * fake history beyond the current quantity, and without changing stock_quantity.
 *
 * Safe to re-run: skips variants that already have a legacy opening reference.
 */
class LegacyStockBackfill
{
    public function __construct(
        private readonly StockMovementService $stockMovements,
    ) {}

    public function run(): int
    {
        $created = 0;

        ProductVariant::query()
            ->where('stock_quantity', '>', 0)
            ->with('product')
            ->orderBy('id')
            ->chunkById(100, function ($variants) use (&$created): void {
                foreach ($variants as $variant) {
                    $businessId = $variant->product?->business_id;

                    if ($businessId === null) {
                        continue;
                    }

                    $business = Business::query()->find($businessId);

                    if ($business === null) {
                        continue;
                    }

                    $movement = $this->stockMovements->recordLegacyOpeningBalance($business, $variant);

                    if ($movement !== null && $movement->wasRecentlyCreated) {
                        $created++;
                    }
                }
            });

        return $created;
    }
}
