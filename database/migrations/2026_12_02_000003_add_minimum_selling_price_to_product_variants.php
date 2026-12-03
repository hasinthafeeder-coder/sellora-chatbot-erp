<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 / REQ-NEG foundation — per-variant minimum selling price floor.
 *
 * Null means "use catalog selling price as the negotiation floor" (Q3 decision).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->decimal('minimum_selling_price', 12, 2)
                ->nullable()
                ->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('minimum_selling_price');
        });
    }
};
