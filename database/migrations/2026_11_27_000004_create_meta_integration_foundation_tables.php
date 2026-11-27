<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Meta OAuth state, webhook inbox, and cross-tenant external-account uniqueness.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_oauth_states', function (Blueprint $table) {
            $table->id();
            $table->uuid('state')->unique();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 64);
            $table->string('redirect_path')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'platform']);
            $table->index(['expires_at']);
        });

        Schema::create('platform_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 64);
            $table->foreignId('platform_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_event_id')->nullable();
            $table->string('dedupe_key')->nullable();
            $table->string('status', 32)->default('accepted');
            $table->json('headers')->nullable();
            $table->json('payload');
            $table->text('error_message')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'dedupe_key'], 'platform_webhook_events_platform_dedupe_unique');
            $table->index(['platform', 'status']);
            $table->index(['business_id', 'received_at']);
            $table->index(['platform_connection_id']);
        });

        Schema::table('platform_connections', function (Blueprint $table) {
            $table->boolean('outbound_enabled')->default(true)->after('webhook_subscribed');
            $table->json('provider_metadata')->nullable()->after('outbound_enabled');
        });

        // One active external account per platform across tenants (PostgreSQL).
        // SQLite tests rely on PlatformConnectionService transactional checks.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement("
                CREATE UNIQUE INDEX platform_connections_active_external_unique
                ON platform_connections (platform, external_account_id)
                WHERE external_account_id IS NOT NULL
                  AND disconnected_at IS NULL
                  AND status <> 'disconnected'
            ");
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS platform_connections_active_external_unique');
        }

        Schema::table('platform_connections', function (Blueprint $table) {
            $table->dropColumn(['outbound_enabled', 'provider_metadata']);
        });

        Schema::dropIfExists('platform_webhook_events');
        Schema::dropIfExists('platform_oauth_states');
    }
};
