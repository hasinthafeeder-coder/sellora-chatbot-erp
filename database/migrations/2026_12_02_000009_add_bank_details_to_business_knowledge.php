<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase D / REQ-BANK (Q1 option A) — tenant bank-transfer display fields.
 *
 * Extends business_knowledge (no separate table). Customer-safe display data only:
 * never API keys, passwords, or other secrets. All columns nullable and additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_knowledge', function (Blueprint $table) {
            $table->string('bank_name', 120)->nullable();
            $table->string('account_name', 160)->nullable();
            $table->string('account_number', 40)->nullable();
            $table->string('branch', 160)->nullable();
            $table->text('bank_transfer_instructions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('business_knowledge', function (Blueprint $table) {
            $table->dropColumn([
                'bank_name',
                'account_name',
                'account_number',
                'branch',
                'bank_transfer_instructions',
            ]);
        });
    }
};
