<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Explicit per-business module overrides set by platform admins.
 *
 * Absence of a row means the module default from BusinessModule::defaultEnabled()
 * applies, so existing businesses need no backfill and keep today's behaviour.
 * Disabling a module never deletes tenant data or external connections.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_module_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('module', 40);
            $table->boolean('is_enabled');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'module'], 'business_module_entitlements_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_module_entitlements');
    }
};
