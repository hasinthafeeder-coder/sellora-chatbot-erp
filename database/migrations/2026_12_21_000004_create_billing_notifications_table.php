<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outbox of billing/subscription notifications (one row per recipient).
 *
 * dedupe_key prevents duplicate notifications on callback retries. status
 * distinguishes "not sent (email disabled)", "sent" (accepted by the mail
 * transport) and "failed" so admins can follow up manually.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key', 191);
            $table->string('type', 64);
            $table->string('audience', 16);
            $table->string('recipient_email', 191);
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('business_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('billing_owner_id')->nullable()->constrained('billing_owners')->nullOnDelete();
            $table->string('subject', 191);
            $table->json('context')->nullable();
            $table->string('status', 24);
            $table->string('mailer', 32)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->unique('dedupe_key', 'billing_notifications_dedupe_unique');
            $table->index(['status', 'created_at']);
            $table->index(['business_id', 'created_at']);
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_notifications');
    }
};
