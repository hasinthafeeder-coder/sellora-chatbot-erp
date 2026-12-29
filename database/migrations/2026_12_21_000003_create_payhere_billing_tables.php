<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PayHere recurring authorizations ("agreements") and verified notifications.
 *
 * One agreement per PayHere order_id (the recurring authorization). Every
 * signature-verified notification is stored once (dedupe_key) with its
 * processing outcome, so initial payments, renewals, failures and chargebacks
 * stay reconcilable. No card numbers, card holder names, merchant secrets or
 * raw callback bodies are stored.
 *
 * Additive only. Financial rows use restrictOnDelete for businesses / billing
 * owners so payment history cannot be silently removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_payhere_agreements', function (Blueprint $table) {
            $table->id();
            $table->string('order_id', 64);
            $table->foreignId('business_id')->constrained()->restrictOnDelete();
            $table->foreignId('billing_owner_id')->constrained('billing_owners')->restrictOnDelete();
            $table->foreignId('initiated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('plan_code', 64);
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3);
            $table->string('recurrence', 32);
            $table->string('duration', 32);
            $table->string('environment', 16);
            $table->string('merchant_id', 32);
            $table->string('status', 32);
            $table->string('payhere_subscription_id', 64)->nullable();
            $table->string('payment_method', 32)->nullable();
            $table->unsignedInteger('installments_paid')->default(0);
            $table->date('next_charge_date')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('last_payment_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_reason', 255)->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->foreignId('cancellation_requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->boolean('requires_admin_action')->default(false);
            $table->string('admin_action_reason', 255)->nullable();
            $table->foreignId('latest_billing_subscription_id')
                ->nullable()
                ->constrained('billing_subscriptions')
                ->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('order_id', 'billing_payhere_agreements_order_unique');
            $table->unique('payhere_subscription_id', 'billing_payhere_agreements_subscription_unique');
            $table->index(['billing_owner_id', 'status']);
            $table->index(['business_id', 'status']);
            $table->index(['requires_admin_action', 'updated_at']);
        });

        Schema::create('billing_payhere_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('dedupe_key', 64);
            $table->foreignId('agreement_id')
                ->nullable()
                ->constrained('billing_payhere_agreements')
                ->restrictOnDelete();
            $table->foreignId('business_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('billing_owner_id')->nullable()->constrained('billing_owners')->restrictOnDelete();
            $table->string('order_id', 64);
            $table->string('payhere_payment_id', 64)->nullable();
            $table->string('payhere_subscription_id', 64)->nullable();
            $table->string('message_type', 48)->nullable();
            $table->smallInteger('status_code');
            $table->string('status_message', 255)->nullable();
            $table->string('kind', 24);
            $table->decimal('expected_amount', 12, 2)->nullable();
            $table->string('expected_currency', 3)->nullable();
            $table->decimal('confirmed_amount', 12, 2)->nullable();
            $table->string('confirmed_currency', 3)->nullable();
            $table->boolean('signature_verified')->default(false);
            $table->string('outcome', 40);
            $table->string('outcome_reason', 255)->nullable();
            $table->string('payment_method', 32)->nullable();
            $table->smallInteger('item_rec_status')->nullable();
            $table->date('item_rec_date_next')->nullable();
            $table->unsignedInteger('item_rec_install_paid')->nullable();
            $table->foreignId('billing_subscription_id')
                ->nullable()
                ->constrained('billing_subscriptions')
                ->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique('dedupe_key', 'billing_payhere_notifications_dedupe_unique');
            $table->index(['agreement_id', 'received_at']);
            $table->index('payhere_payment_id');
            $table->index(['outcome', 'received_at']);
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_payhere_notifications');
        Schema::dropIfExists('billing_payhere_agreements');
    }
};
