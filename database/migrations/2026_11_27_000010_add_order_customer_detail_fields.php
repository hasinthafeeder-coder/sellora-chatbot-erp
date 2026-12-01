<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persist chat-collected customer fulfilment contact details on proposed/draft orders.
 *
 * Does not implement Task 32 confirmation, delivery workflow, or COD collection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('postal_code')->nullable()->after('delivery_address');
            $table->string('customer_phone_secondary')->nullable()->after('customer_phone');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['postal_code', 'customer_phone_secondary']);
        });
    }
};
