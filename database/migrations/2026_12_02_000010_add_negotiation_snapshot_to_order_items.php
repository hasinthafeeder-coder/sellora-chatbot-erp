<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase D / REQ-NEG — explicit negotiated-price snapshot on order lines.
 *
 * `unit_price` remains the price actually charged. When `is_negotiated` is true,
 * `list_unit_price` records the catalog selling price at create time.
 * Additive; existing rows default to not negotiated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('is_negotiated')->default(false);
            $table->decimal('list_unit_price', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['is_negotiated', 'list_unit_price']);
        });
    }
};
