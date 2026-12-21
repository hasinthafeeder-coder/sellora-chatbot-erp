<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive tables for Meta Marketing spend sync, commerce webhook hardening,
 * and courier adapter framework. No destructive changes; no fabricated data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_marketing_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('status', 32)->default('disconnected'); // connected|disconnected|error
            $table->string('ad_account_id', 64)->nullable();
            $table->string('ad_account_name', 255)->nullable();
            $table->text('credentials_encrypted')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->string('last_sync_cursor', 255)->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('business_id');
        });

        Schema::create('meta_ad_entities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('meta_marketing_connection_id')->constrained('meta_marketing_connections')->cascadeOnDelete();
            $table->string('entity_type', 32); // campaign|adset|ad
            $table->string('external_id', 64);
            $table->string('parent_external_id', 64)->nullable();
            $table->string('name', 500)->nullable();
            $table->string('status', 64)->nullable();
            $table->json('raw')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['meta_marketing_connection_id', 'entity_type', 'external_id'], 'meta_ad_entities_conn_type_ext_uidx');
            $table->index(['business_id', 'entity_type']);
        });

        Schema::create('meta_ad_insight_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('meta_marketing_connection_id')->constrained('meta_marketing_connections')->cascadeOnDelete();
            $table->date('insight_date');
            $table->string('level', 16)->default('ad'); // account|campaign|adset|ad
            $table->string('external_id', 64); // entity id at level
            $table->string('campaign_id', 64)->nullable();
            $table->string('adset_id', 64)->nullable();
            $table->string('ad_id', 64)->nullable();
            $table->decimal('spend', 12, 2)->nullable(); // null = not provided by API
            $table->unsignedBigInteger('impressions')->nullable();
            $table->unsignedBigInteger('clicks')->nullable();
            $table->string('currency', 3)->default('LKR');
            $table->json('raw')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['meta_marketing_connection_id', 'insight_date', 'level', 'external_id'],
                'meta_ad_insight_days_uidx'
            );
            $table->index(['business_id', 'insight_date']);
            $table->index(['business_id', 'ad_id', 'insight_date']);
        });

        Schema::create('courier_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider', 64); // registered adapter key only
            $table->string('status', 32)->default('disconnected');
            $table->text('credentials_encrypted')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'provider']);
        });

        Schema::create('courier_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('courier_connection_id')->constrained('courier_connections')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('idempotency_key', 191);
            $table->string('status', 32)->default('pending'); // pending|booked|failed|cancelled|in_transit|delivered
            $table->string('provider_shipment_id', 191)->nullable();
            $table->string('tracking_number', 191)->nullable();
            $table->string('tracking_url', 500)->nullable();
            $table->json('request_snapshot')->nullable();
            $table->json('provider_response')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('booked_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'order_id']);
            $table->index(['courier_connection_id', 'provider_shipment_id']);
        });

        Schema::table('commerce_connections', function (Blueprint $table) {
            $table->string('webhook_endpoint_token', 64)->nullable()->after('webhook_secret');
        });
    }

    public function down(): void
    {
        Schema::table('commerce_connections', function (Blueprint $table) {
            $table->dropColumn('webhook_endpoint_token');
        });

        Schema::dropIfExists('courier_shipments');
        Schema::dropIfExists('courier_connections');
        Schema::dropIfExists('meta_ad_insight_days');
        Schema::dropIfExists('meta_ad_entities');
        Schema::dropIfExists('meta_marketing_connections');
    }
};
