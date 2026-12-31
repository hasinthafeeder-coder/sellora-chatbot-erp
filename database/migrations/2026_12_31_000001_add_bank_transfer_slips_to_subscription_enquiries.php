<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant payment slips and customer-facing messages for bank-transfer billing.
 *
 * Additive only. The unique index stops one bank transfer from paying twice; it fails,
 * without changing any row, if duplicate references already exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_enquiries', function (Blueprint $table) {
            $table->string('evidence_path')->nullable();
            $table->string('evidence_original_name')->nullable();
            $table->string('customer_reference', 120)->nullable();
            $table->text('customer_message')->nullable();
            $table->unique('payment_reference');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_enquiries', function (Blueprint $table) {
            $table->dropUnique(['payment_reference']);
        });

        Schema::table('subscription_enquiries', function (Blueprint $table) {
            $table->dropColumn(['evidence_path', 'evidence_original_name', 'customer_reference', 'customer_message']);
        });
    }
};
