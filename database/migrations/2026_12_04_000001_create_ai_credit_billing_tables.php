<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sellora Billing Architecture V1.1 — AI credit metering foundation.
 *
 * Separate from hybrid successful_ai_reply unit billing.
 * No payment-gateway capture; purchased credits require a verified payment reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32);
            $table->string('plan_code', 64)->default('sellora_standard');
            $table->decimal('price_amount', 12, 2);
            $table->string('currency', 3)->default('LKR');
            $table->timestamp('current_period_starts_at');
            $table->timestamp('current_period_ends_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('idempotency_key', 191);
            $table->foreignId('activated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'billing_subscriptions_business_idempotency_unique');
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'current_period_ends_at']);
        });

        Schema::create('ai_model_rate_cards', function (Blueprint $table) {
            $table->id();
            $table->string('version', 64);
            $table->string('provider', 64);
            $table->string('model', 128);
            $table->string('currency', 3)->default('USD');
            $table->decimal('input_token_rate', 18, 10)->nullable();
            $table->decimal('output_token_rate', 18, 10)->nullable();
            $table->decimal('thinking_token_rate', 18, 10)->nullable();
            $table->decimal('image_unit_rate', 18, 10)->nullable();
            $table->decimal('audio_unit_rate', 18, 10)->nullable();
            $table->unsignedInteger('safe_reservation_input_tokens')->nullable();
            $table->unsignedInteger('safe_reservation_output_tokens')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['version', 'provider', 'model'], 'ai_model_rate_cards_version_provider_model_unique');
            $table->index(['provider', 'model', 'is_active', 'effective_from']);
        });

        Schema::create('billing_fx_rate_rules', function (Blueprint $table) {
            $table->id();
            $table->string('version', 64)->unique();
            $table->string('base_currency', 3);
            $table->string('quote_currency', 3);
            $table->decimal('rate', 18, 8);
            $table->string('source', 128)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['base_currency', 'quote_currency', 'is_active', 'effective_from']);
        });

        Schema::create('billing_credit_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('source', 32);
            $table->decimal('original_amount', 12, 2);
            $table->decimal('remaining_amount', 12, 2);
            $table->string('currency', 3)->default('LKR');
            $table->timestamp('allocated_at');
            $table->timestamp('expires_at');
            $table->string('idempotency_key', 191);
            $table->string('purchase_reference', 191)->nullable();
            $table->boolean('is_restricted')->default(false);
            $table->foreignId('allocated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'billing_credit_allocations_business_idempotency_unique');
            $table->index(['business_id', 'expires_at', 'remaining_amount']);
            $table->index(['business_id', 'source']);
            $table->index(['purchase_reference']);
        });

        Schema::create('billing_credit_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 191);
            $table->decimal('reserved_amount', 12, 2);
            $table->decimal('settled_amount', 12, 2)->default('0.00');
            $table->decimal('released_amount', 12, 2)->default('0.00');
            $table->string('currency', 3)->default('LKR');
            $table->string('status', 32);
            $table->string('provider', 64)->nullable();
            $table->string('model', 128)->nullable();
            $table->string('modality', 32)->nullable();
            $table->timestamp('reserved_at');
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('allocation_holds')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'billing_credit_reservations_business_idempotency_unique');
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'reserved_at']);
        });

        Schema::create('billing_credit_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('entry_type', 32);
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('LKR');
            $table->foreignId('allocation_id')
                ->nullable()
                ->constrained('billing_credit_allocations')
                ->nullOnDelete();
            $table->foreignId('reservation_id')
                ->nullable()
                ->constrained('billing_credit_reservations')
                ->nullOnDelete();
            $table->string('idempotency_key', 191);
            $table->string('reason')->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'billing_credit_ledger_business_idempotency_unique');
            $table->index(['business_id', 'occurred_at']);
            $table->index(['business_id', 'entry_type']);
            $table->index(['allocation_id']);
            $table->index(['reservation_id']);
        });

        Schema::create('ai_provider_usage_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 191);
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('source_message_id')->nullable();
            $table->string('provider', 64);
            $table->string('model', 128)->nullable();
            $table->string('modality', 32)->default('text');
            $table->string('outcome', 32);
            $table->boolean('billable_to_customer')->default(false);
            $table->string('token_usage_source', 32)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('thinking_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();
            $table->unsignedInteger('image_units')->nullable();
            $table->unsignedInteger('audio_units')->nullable();
            $table->string('rate_card_version', 64)->nullable();
            $table->string('fx_rate_version', 64)->nullable();
            $table->string('credit_conversion_version', 64)->nullable();
            $table->decimal('credit_conversion_multiplier', 8, 4)->nullable();
            $table->string('provider_cost_currency', 3)->nullable();
            $table->decimal('estimated_provider_cost', 12, 2)->nullable();
            $table->decimal('estimated_provider_cost_lkr', 12, 2)->nullable();
            $table->decimal('reconciled_provider_cost_lkr', 12, 2)->nullable();
            $table->string('provider_cost_status', 32);
            $table->decimal('customer_credit_debit_lkr', 12, 2)->nullable();
            $table->foreignId('reservation_id')
                ->nullable()
                ->constrained('billing_credit_reservations')
                ->nullOnDelete();
            $table->unsignedSmallInteger('attempt_count')->default(1);
            $table->string('provider_request_id', 191)->nullable();
            $table->json('diagnostic_metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'ai_provider_usage_attempts_business_idempotency_unique');
            $table->index(['business_id', 'occurred_at']);
            $table->index(['business_id', 'provider', 'model']);
            $table->index(['business_id', 'modality']);
            $table->index(['business_id', 'provider_cost_status']);
            $table->index(['conversation_id']);
        });

        Schema::create('ai_cost_reconciliation_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('provider_usage_attempt_id')
                ->nullable()
                ->constrained('ai_provider_usage_attempts')
                ->nullOnDelete();
            $table->string('idempotency_key', 191)->unique();
            $table->decimal('estimated_cost_lkr', 12, 2)->nullable();
            $table->decimal('reconciled_cost_lkr', 12, 2)->nullable();
            $table->decimal('difference_lkr', 12, 2)->nullable();
            $table->string('status', 32);
            $table->string('reason')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['provider_usage_attempt_id']);
        });

        Schema::create('billing_low_credit_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('threshold_key', 64);
            $table->string('cycle_key', 191);
            $table->decimal('threshold_percent', 5, 2);
            $table->decimal('allowance_amount', 12, 2);
            $table->decimal('consumed_amount', 12, 2);
            $table->string('channel', 64)->default('recorded_event');
            $table->string('delivery_status', 32)->default('recorded');
            $table->timestamp('notified_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(
                ['business_id', 'threshold_key', 'cycle_key'],
                'billing_low_credit_notifications_dedup_unique'
            );
            $table->index(['business_id', 'notified_at']);
        });

        Schema::create('billing_reporting_daily_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('summary_date');
            $table->string('currency', 3)->default('LKR');
            $table->unsignedInteger('ai_request_count')->default(0);
            $table->unsignedInteger('text_request_count')->default(0);
            $table->unsignedInteger('image_request_count')->default(0);
            $table->unsignedInteger('audio_request_count')->default(0);
            $table->decimal('customer_credit_debits', 12, 2)->default('0.00');
            $table->decimal('estimated_provider_cost_lkr', 12, 2)->default('0.00');
            $table->decimal('reconciled_provider_cost_lkr', 12, 2)->default('0.00');
            $table->unsignedInteger('incomplete_cost_count')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'summary_date'], 'billing_reporting_daily_business_date_unique');
            $table->index(['summary_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_reporting_daily_summaries');
        Schema::dropIfExists('billing_low_credit_notifications');
        Schema::dropIfExists('ai_cost_reconciliation_records');
        Schema::dropIfExists('ai_provider_usage_attempts');
        Schema::dropIfExists('billing_credit_ledger_entries');
        Schema::dropIfExists('billing_credit_reservations');
        Schema::dropIfExists('billing_credit_allocations');
        Schema::dropIfExists('billing_fx_rate_rules');
        Schema::dropIfExists('ai_model_rate_cards');
        Schema::dropIfExists('billing_subscriptions');
    }
};
