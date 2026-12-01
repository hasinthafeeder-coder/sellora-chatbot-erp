<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Local Feeder Integration grant registry (Sellora tenant side).
 *
 * Stores encrypted grant tokens only. Service client secrets stay in env/config.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feeder_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('grant_uuid', 64);
            $table->text('grant_token');
            $table->string('feeder_company_uuid', 64);
            $table->string('external_business_id', 128)->nullable();
            $table->string('environment_namespace', 64);
            $table->string('external_tenant_id', 191);
            $table->string('status', 32);
            $table->string('company_name')->nullable();
            $table->json('scopes')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->string('last_eligibility_status', 64)->nullable();
            $table->json('last_eligibility_reason_codes')->nullable();
            $table->json('last_eligibility_hints')->nullable();
            $table->timestamp('last_eligibility_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revocation_reason')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['feeder_company_uuid']);
            $table->unique(['grant_uuid']);
        });

        // One active Feeder connection per Sellora business.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement("
                CREATE UNIQUE INDEX feeder_connections_active_business_unique
                ON feeder_connections (business_id)
                WHERE revoked_at IS NULL
                  AND status = 'connected'
            ");
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS feeder_connections_active_business_unique');
        }

        Schema::dropIfExists('feeder_connections');
    }
};
