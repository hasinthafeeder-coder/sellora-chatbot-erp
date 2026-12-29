<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records the bank-transfer amount actually received during manual verification.
 *
 * Additive and nullable: existing rows are untouched. down() drops only these
 * two columns (their values are lost on rollback; enquiries themselves remain).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_enquiries', function (Blueprint $table) {
            $table->decimal('verified_amount', 12, 2)->nullable()->after('payment_reference');
            $table->string('verified_currency', 3)->nullable()->after('verified_amount');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_enquiries', function (Blueprint $table) {
            $table->dropColumn(['verified_amount', 'verified_currency']);
        });
    }
};
