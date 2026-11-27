<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scope orders to businesses and strengthen historical item snapshots.
     *
     * Non-destructive: adds columns only. Existing order rows are not removed.
     * Local databases currently have zero order rows, so a non-null business FK is safe.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('business_id')
                ->after('id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->after('conversation_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('idempotency_key')->nullable()->after('validation_errors');

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'status']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('sku')->nullable()->after('variant_name');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('sku');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'idempotency_key']);
            $table->dropIndex(['business_id', 'status']);
            $table->dropConstrainedForeignId('created_by_user_id');
            $table->dropConstrainedForeignId('business_id');
            $table->dropColumn('idempotency_key');
        });
    }
};
