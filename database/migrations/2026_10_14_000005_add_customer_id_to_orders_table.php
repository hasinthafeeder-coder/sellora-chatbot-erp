<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional authoritative customer link on sales orders.
     *
     * Non-destructive: adds a nullable FK only. Existing orders keep null customer_id
     * and retain any denormalized customer_name / customer_phone snapshots.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('customer_id')
                ->nullable()
                ->after('created_by_user_id')
                ->constrained('customers')
                ->restrictOnDelete();

            $table->index(['business_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'customer_id']);
            $table->dropConstrainedForeignId('customer_id');
        });
    }
};
