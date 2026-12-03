<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive Meta connection verification fields + pending OAuth asset selection.
 *
 * Preserves existing platform_connections and oauth state rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_connections', function (Blueprint $table) {
            $table->string('verification_status', 32)->nullable()->after('status');
            $table->timestamp('last_verified_at')->nullable()->after('last_checked_at');
            $table->string('last_error_category', 64)->nullable()->after('last_verified_at');
            $table->json('granted_scopes')->nullable()->after('provider_metadata');
        });

        Schema::create('platform_oauth_pending_selections', function (Blueprint $table) {
            $table->id();
            $table->uuid('selection_token')->unique();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 64);
            $table->text('assets')->nullable(); // encrypted JSON payload (tokens included)
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'platform']);
            $table->index(['expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_oauth_pending_selections');

        Schema::table('platform_connections', function (Blueprint $table) {
            $table->dropColumn([
                'verification_status',
                'last_verified_at',
                'last_error_category',
                'granted_scopes',
            ]);
        });
    }
};
