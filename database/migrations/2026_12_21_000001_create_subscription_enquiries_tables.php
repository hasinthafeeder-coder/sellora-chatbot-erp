<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enquiry-based subscription acquisition (payment-gateway-free launch).
 *
 * Additive only: existing billing, Stripe, subscription and credit tables are untouched.
 * No card or bank credential data is stored — only the admin-entered transfer reference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_enquiries', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32);
            $table->string('status', 32);
            $table->string('plan_code', 64);
            $table->string('plan_name', 120);
            $table->decimal('quoted_amount', 12, 2);
            $table->string('currency', 3);
            $table->string('full_name', 120);
            $table->string('business_name', 160);
            $table->string('email', 191);
            $table->string('contact_number', 40);
            $table->text('estimated_requirements')->nullable();
            $table->text('message')->nullable();
            $table->string('duplicate_fingerprint', 64);
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_business_id')->nullable()->constrained('businesses')->nullOnDelete();
            $table->foreignId('business_id')->nullable()->constrained('businesses')->nullOnDelete();
            $table->foreignId('assigned_admin_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('contacted_at')->nullable();
            $table->timestamp('bank_transfer_requested_at')->nullable();
            $table->timestamp('payment_evidence_received_at')->nullable();
            $table->timestamp('payment_verified_at')->nullable();
            $table->foreignId('payment_verified_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('payment_method', 32)->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('billing_subscription_id')->nullable()->constrained('billing_subscriptions')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique('reference', 'subscription_enquiries_reference_unique');
            $table->index(['status', 'created_at']);
            $table->index(['duplicate_fingerprint', 'created_at']);
            $table->index('submitted_business_id');
            $table->index('business_id');
        });

        Schema::create('subscription_enquiry_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_enquiry_id')->constrained('subscription_enquiries')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->text('note')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');

            $table->index(['subscription_enquiry_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_enquiry_events');
        Schema::dropIfExists('subscription_enquiries');
    }
};
