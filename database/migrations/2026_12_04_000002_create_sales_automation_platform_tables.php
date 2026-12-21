<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive sales-automation tables: follow-ups, Meta attribution, delivery fee rules,
 * and commerce store connections. Safe to run on existing tenants; no destructive changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_follow_up_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->unsignedInteger('delay_minutes')->default(60);
            $table->unsignedTinyInteger('max_follow_ups')->default(1);
            $table->string('message_template', 1000)->nullable();
            $table->string('working_hours_start', 5)->nullable(); // HH:MM Asia/Colombo local
            $table->string('working_hours_end', 5)->nullable();
            $table->boolean('cancel_on_order')->default(true);
            $table->timestamps();

            $table->unique('business_id');
        });

        Schema::create('conversation_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence')->default(1);
            $table->string('status', 32); // scheduled|sent|cancelled|failed|skipped
            $table->timestamp('scheduled_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 64)->nullable();
            $table->foreignId('sent_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('idempotency_key', 191);
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique('idempotency_key');
            $table->index(['business_id', 'status', 'scheduled_at']);
            $table->index(['conversation_id', 'status']);
        });

        Schema::create('conversation_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->string('platform', 32)->default('whatsapp');
            $table->string('source_type', 64)->nullable(); // e.g. ad
            $table->string('source_id', 191)->nullable();
            $table->string('ctwa_clid', 255)->nullable();
            $table->string('campaign_id', 191)->nullable();
            $table->string('adset_id', 191)->nullable();
            $table->string('ad_id', 191)->nullable();
            $table->string('headline', 500)->nullable();
            $table->json('raw_referral')->nullable();
            $table->string('observation_quality', 32)->default('observed'); // observed|partial
            $table->timestamp('observed_at');
            $table->timestamps();

            $table->index(['business_id', 'conversation_id']);
            $table->index(['business_id', 'source_id']);
            $table->index(['business_id', 'ctwa_clid']);
        });

        Schema::create('order_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('conversation_attribution_id')->constrained('conversation_attributions')->cascadeOnDelete();
            $table->string('link_quality', 32)->default('observed'); // observed|inferred
            $table->timestamp('linked_at');
            $table->timestamps();

            $table->unique('order_id');
            $table->index(['business_id', 'conversation_attribution_id']);
        });

        Schema::create('delivery_fee_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('match_type', 32); // islandwide|district|city|postal
            $table->string('match_value', 191)->nullable();
            $table->decimal('fee_amount', 12, 2);
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['business_id', 'is_active', 'priority']);
        });

        Schema::create('commerce_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('provider', 32); // shopify|woocommerce
            $table->string('status', 32)->default('disconnected'); // connected|disconnected|error
            $table->string('shop_domain', 255)->nullable();
            $table->text('credentials_encrypted')->nullable();
            $table->string('webhook_secret', 255)->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'provider']);
            $table->index(['provider', 'status']);
        });

        Schema::create('commerce_sync_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('commerce_connection_id')->constrained('commerce_connections')->cascadeOnDelete();
            $table->string('external_event_id', 191);
            $table->string('event_type', 64);
            $table->string('status', 32)->default('accepted'); // accepted|processed|failed|ignored
            $table->json('payload')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['commerce_connection_id', 'external_event_id'], 'commerce_sync_events_conn_ext_uidx');
            $table->index(['business_id', 'status']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('follow_up_eligible_at')->nullable()->after('last_customer_inbound_at');
            $table->boolean('follow_up_opt_out')->default(false)->after('follow_up_eligible_at');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('external_commerce_key', 191)->nullable()->after('is_active');
            $table->unique(['business_id', 'external_commerce_key'], 'products_business_external_commerce_uidx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_business_external_commerce_uidx');
            $table->dropColumn('external_commerce_key');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['follow_up_eligible_at', 'follow_up_opt_out']);
        });

        Schema::dropIfExists('commerce_sync_events');
        Schema::dropIfExists('commerce_connections');
        Schema::dropIfExists('delivery_fee_rules');
        Schema::dropIfExists('order_attributions');
        Schema::dropIfExists('conversation_attributions');
        Schema::dropIfExists('conversation_follow_ups');
        Schema::dropIfExists('conversation_follow_up_settings');
    }
};
