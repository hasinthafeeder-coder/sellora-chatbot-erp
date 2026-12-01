<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hybrid AI usage billing foundation.
 *
 * Plans, tenant assignments, immutable usage ledger, and period summaries.
 * No payment gateway, invoices, or commercially seeded prices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64);
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->string('billing_period_kind', 32);
            $table->string('billing_unit', 64);
            $table->unsignedInteger('included_units');
            $table->decimal('extra_unit_rate', 12, 2);
            $table->string('currency', 3);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('code');
            $table->index(['is_active', 'name']);
        });

        Schema::create('business_billing_plan_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('billing_plan_id')->constrained('billing_plans')->restrictOnDelete();
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'effective_from']);
            $table->index(['business_id', 'effective_until']);
        });

        Schema::create('ai_usage_billing_period_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('period_key', 32);
            $table->timestamp('period_starts_at');
            $table->timestamp('period_ends_at');
            $table->foreignId('billing_plan_id')->nullable()->constrained('billing_plans')->nullOnDelete();
            $table->string('currency', 3)->nullable();
            $table->unsignedInteger('included_allowance')->default(0);
            $table->unsignedInteger('total_eligible_units')->default(0);
            $table->unsignedInteger('included_units_consumed')->default(0);
            $table->unsignedInteger('extra_billable_units')->default(0);
            $table->decimal('estimated_extra_charges', 12, 2)->default('0.00');
            $table->unsignedInteger('unconfigured_skipped_units')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'period_key'], 'ai_usage_period_summary_business_period_unique');
            $table->index(['business_id', 'period_starts_at']);
        });

        Schema::create('ai_usage_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('period_key', 32);
            $table->timestamp('period_starts_at');
            $table->timestamp('period_ends_at');
            $table->string('idempotency_key', 191);
            $table->string('event_type', 32);
            $table->string('billing_unit', 64);
            $table->string('source_event_type', 64);
            $table->unsignedBigInteger('source_message_id')->nullable();
            $table->unsignedBigInteger('source_conversation_id')->nullable();
            $table->integer('quantity');
            $table->timestamp('usage_recorded_at');
            $table->foreignId('billing_plan_id')->nullable()->constrained('billing_plans')->nullOnDelete();
            $table->string('plan_code_snapshot', 64)->nullable();
            $table->unsignedInteger('included_allowance_snapshot')->nullable();
            $table->decimal('extra_unit_rate_snapshot', 12, 2)->nullable();
            $table->string('currency_snapshot', 3)->nullable();
            $table->unsignedInteger('included_units_consumed')->default(0);
            $table->unsignedInteger('extra_billable_units')->default(0);
            $table->decimal('extra_charge_amount', 12, 2)->default('0.00');
            $table->string('processing_outcome', 64);
            $table->json('diagnostic_metadata')->nullable();
            $table->foreignId('reverses_ledger_entry_id')
                ->nullable()
                ->constrained('ai_usage_ledger_entries')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['business_id', 'idempotency_key'],
                'ai_usage_ledger_business_idempotency_unique'
            );
            $table->index(['business_id', 'period_key']);
            $table->index(['business_id', 'usage_recorded_at']);
            $table->index(['business_id', 'processing_outcome']);
            $table->index('source_message_id');
            $table->index('source_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_ledger_entries');
        Schema::dropIfExists('ai_usage_billing_period_summaries');
        Schema::dropIfExists('business_billing_plan_assignments');
        Schema::dropIfExists('billing_plans');
    }
};
