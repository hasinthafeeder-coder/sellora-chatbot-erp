<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chatbot Control Center foundation.
 *
 * chatbot_settings: one optional row per business. Absence means Not Configured.
 * platform_connections: tenant-owned channel accounts. No fake OAuth/tokens seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32);
            $table->timestamps();

            $table->unique('business_id');
        });

        Schema::create('platform_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 64);
            $table->string('external_account_id')->nullable();
            $table->string('display_name')->nullable();
            $table->string('status', 32);
            $table->text('credentials')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('webhook_subscribed')->default(false);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'platform']);
            $table->index(['business_id', 'status']);

            /*
             | Real integration identity: one external account/page per platform
             | per business. PostgreSQL UNIQUE allows multiple NULLs for
             | external_account_id (pre-OAuth placeholders, if ever needed).
             */
            $table->unique(
                ['business_id', 'platform', 'external_account_id'],
                'platform_connections_business_platform_account_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_connections');
        Schema::dropIfExists('chatbot_settings');
    }
};
