<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable outbox for Meta Conversions API (business messaging) events.
 *
 * One logical event per (business, order, event_kind); `event_id` is globally
 * unique. Meta does not deduplicate business-messaging events, so these
 * constraints are the only duplicate guard. Rows are history: never deleted
 * when a module is disabled or a connection is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_conversion_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('event_kind', 40);
            $table->string('event_name', 40);
            $table->string('event_id', 191);
            $table->string('status', 32)->default('pending');
            $table->decimal('value', 12, 2);
            $table->string('currency', 3);
            $table->timestamp('event_time');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->string('claim_token', 64)->nullable();
            $table->string('status_reason', 64)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->string('dataset_id', 64)->nullable();
            $table->json('provider_response')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'order_id', 'event_kind'], 'meta_conversion_events_logical_uidx');
            $table->unique('event_id', 'meta_conversion_events_event_id_uidx');
            $table->index(['status', 'next_attempt_at'], 'meta_conversion_events_due_idx');
            $table->index(['business_id', 'status'], 'meta_conversion_events_business_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_conversion_events');
    }
};
