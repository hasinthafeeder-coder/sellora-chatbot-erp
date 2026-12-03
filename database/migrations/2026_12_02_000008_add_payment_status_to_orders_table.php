<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase C — denormalised payment display state on orders.
 *
 * Maintained transactionally by OrderPaymentService. Never part of
 * `orders.status`. Historical rows default to `unpaid`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('payment_status', 32)->nullable()->default('unpaid')->after('payment_method');
            $table->index(['business_id', 'payment_status']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'payment_status']);
            $table->dropColumn('payment_status');
        });
    }
};
