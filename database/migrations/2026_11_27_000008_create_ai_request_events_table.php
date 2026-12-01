<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable AI gateway request telemetry for reliability analytics.
 *
 * Why this table exists:
 * - AiRequestTelemetry previously wrote only to application logs.
 * - Parsing log files on analytics page requests is forbidden and unreliable.
 * - Message metadata alone is insufficient: recovered turns clear ai_error,
 *   failure rows omit attempt_count/token usage, and gateway retries are not
 *   separate message rows.
 *
 * One row = one finalized AiGateway::generate() call (not each HTTP retry).
 * attempt_count records bounded retries within that call.
 * Operational only — never a billing ledger and never stores prompts/bodies/keys.
 *
 * Indexes match analytics aggregates:
 * - tenant period scans: (business_id, created_at)
 * - failure category breakdowns: (business_id, outcome, created_at)
 * - platform period totals: (created_at)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_request_events', function (Blueprint $table) {
            $table->id();
            // Indexed tenant scope without hard FK: telemetry must never fail the reply path
            // if a business row is missing/deleted, and unit tests may use synthetic ids.
            $table->unsignedBigInteger('business_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->string('request_id', 64);
            $table->string('outcome', 32);
            $table->string('provider', 64)->default('unknown');
            $table->string('model', 128)->nullable();
            $table->unsignedSmallInteger('attempt_count')->default(1);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->boolean('retryable')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('token_usage_source', 32)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['business_id', 'created_at'], 'ai_request_events_business_created_index');
            $table->index(
                ['business_id', 'outcome', 'created_at'],
                'ai_request_events_business_outcome_created_index'
            );
            $table->index(['created_at'], 'ai_request_events_created_at_index');
            $table->index(['conversation_id'], 'ai_request_events_conversation_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_request_events');
    }
};
