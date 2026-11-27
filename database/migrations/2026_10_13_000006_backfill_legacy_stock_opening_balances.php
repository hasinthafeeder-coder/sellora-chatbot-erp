<?php

use App\Domain\Inventory\Services\LegacyStockBackfill;
use Illuminate\Database\Migrations\Migration;

/**
 * Preserves existing product_variants.stock_quantity values by recording
 * opening-balance movements. Does not reset stock and invents no fake history
 * beyond the currently stored quantity. Safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(LegacyStockBackfill::class)->run();
    }

    public function down(): void
    {
        // Opening-balance audit rows are retained; stock quantities are unchanged.
    }
};
