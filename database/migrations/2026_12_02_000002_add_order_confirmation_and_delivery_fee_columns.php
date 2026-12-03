<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase A — staff confirmation fields + snapshotted delivery fee.
 *
 * Additive / backward-compatible. Historical rows remain draft/proposed with
 * null confirmation fields and null delivery_fee_amount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('confirmed_at')->nullable()->after('status');
            $table->foreignId('confirmed_by_user_id')
                ->nullable()
                ->after('confirmed_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->decimal('delivery_fee_amount', 12, 2)
                ->nullable()
                ->after('subtotal');

            // (business_id, status) already exists from extend_orders_for_business_sales.
            $table->index(['business_id', 'confirmed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'confirmed_at']);
            $table->dropConstrainedForeignId('confirmed_by_user_id');
            $table->dropColumn(['confirmed_at', 'delivery_fee_amount']);
        });
    }
};
