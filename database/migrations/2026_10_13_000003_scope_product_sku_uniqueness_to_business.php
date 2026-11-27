<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Product SKUs become unique per business, not globally.
 *
 * Relaxing a global unique index cannot invent new intra-business duplicates;
 * any such conflict means existing data is already inconsistent and must be
 * resolved manually before this migration can proceed.
 *
 * Variant SKU uniqueness remains global — variant SKU rules are unlocked (§32).
 */
return new class extends Migration
{
    public function up(): void
    {
        $conflicts = DB::table('products')
            ->select('business_id', 'sku', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('business_id', 'sku')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($conflicts->isNotEmpty()) {
            $sample = $conflicts->take(5)->map(function ($row): string {
                return sprintf(
                    'business_id=%s sku=%s count=%s',
                    $row->business_id,
                    $row->sku,
                    $row->aggregate
                );
            })->implode('; ');

            throw new RuntimeException(
                'Cannot scope product SKU uniqueness to business: duplicate (business_id, sku) rows exist. '.$sample
            );
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['sku']);
            $table->unique(['business_id', 'sku']);
        });
    }

    public function down(): void
    {
        $conflicts = DB::table('products')
            ->select('sku', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('sku')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($conflicts->isNotEmpty()) {
            $sample = $conflicts->take(5)->map(function ($row): string {
                return sprintf('sku=%s count=%s', $row->sku, $row->aggregate);
            })->implode('; ');

            throw new RuntimeException(
                'Cannot restore global product SKU uniqueness: duplicate sku values exist across businesses. '.$sample
            );
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'sku']);
            $table->unique(['sku']);
        });
    }
};
