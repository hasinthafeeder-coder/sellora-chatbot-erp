<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase A/C — durable staff inbox independent of outbound delivery.
 *
 * Dedup key: (business_id, type, subject_type, subject_id, reason).
 * Outbound notification delivery remains disabled by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_inbox_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id');
            $table->string('reason', 64);
            $table->string('status', 32)->default('open');
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('summary')->nullable();
            $table->json('context')->nullable();
            $table->string('outbound_delivery_status', 32)->default('disabled');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['business_id', 'type', 'subject_type', 'subject_id', 'reason'],
                'staff_inbox_dedup_unique'
            );
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_inbox_items');
    }
};
