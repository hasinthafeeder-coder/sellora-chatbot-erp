<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant FAQ learning system.
 *
 * business_faqs: approved/draft/archived FAQ answers owned by a business.
 * business_faq_pending_questions: unanswered customer questions awaiting review.
 *
 * Complements business_knowledge.faqs JSON (static knowledge form) — does not replace it.
 * Task 32 remains blocked; this migration does not touch order/fulfilment/COD workflows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_faqs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('canonical_question', 500);
            $table->string('normalized_question_key', 64);
            $table->text('answer');
            $table->json('alternative_phrasings')->nullable();
            $table->string('status', 32);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->index(['business_id', 'status'], 'business_faqs_business_status_index');
            $table->index(['business_id', 'normalized_question_key'], 'business_faqs_business_norm_key_index');
        });

        Schema::create('business_faq_pending_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('source_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->text('original_question');
            $table->string('normalized_question', 500);
            $table->string('normalized_question_key', 64);
            $table->string('pending_dedupe_key', 64)->nullable();
            $table->string('status', 32);
            $table->unsignedInteger('occurrence_count')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('linked_faq_id')->nullable()->constrained('business_faqs')->nullOnDelete();
            $table->string('capture_reason', 64)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status'], 'faq_pending_business_status_index');
            $table->index(['business_id', 'last_seen_at'], 'faq_pending_business_last_seen_index');
            $table->unique(
                ['business_id', 'pending_dedupe_key'],
                'faq_pending_business_dedupe_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_faq_pending_questions');
        Schema::dropIfExists('business_faqs');
    }
};
