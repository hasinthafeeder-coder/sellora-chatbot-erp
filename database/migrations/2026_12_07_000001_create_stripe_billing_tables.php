<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stripe Checkout purchase records + webhook idempotency.
 *
 * Safe additive migration: does not alter commerce/inventory tables.
 * Credits are still granted only through CreditAllocationService after verified payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_payment_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('initiated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 32);
            $table->string('package_code', 64)->nullable();
            $table->string('status', 32);
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3);
            $table->decimal('credit_amount', 12, 2)->nullable();
            $table->string('stripe_price_id', 191)->nullable();
            $table->string('stripe_checkout_session_id', 191)->nullable();
            $table->string('stripe_payment_intent_id', 191)->nullable();
            $table->string('stripe_subscription_id', 191)->nullable();
            $table->string('stripe_customer_id', 191)->nullable();
            $table->string('stripe_invoice_id', 191)->nullable();
            $table->string('idempotency_key', 191);
            $table->timestamp('checkout_created_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamp('disputed_at')->nullable();
            $table->foreignId('credit_allocation_id')
                ->nullable()
                ->constrained('billing_credit_allocations')
                ->nullOnDelete();
            $table->foreignId('billing_subscription_id')
                ->nullable()
                ->constrained('billing_subscriptions')
                ->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key'], 'billing_purchases_business_idempotency_unique');
            $table->unique('stripe_checkout_session_id', 'billing_purchases_checkout_session_unique');
            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'kind']);
            $table->index('stripe_payment_intent_id');
            $table->index('stripe_subscription_id');
        });

        Schema::create('billing_stripe_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('stripe_event_id', 191);
            $table->string('type', 128);
            $table->string('processing_status', 32);
            $table->string('related_checkout_session_id', 191)->nullable();
            $table->unsignedBigInteger('related_purchase_id')->nullable();
            $table->text('error_message')->nullable();
            $table->json('payload_summary')->nullable();
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique('stripe_event_id', 'billing_stripe_webhook_events_event_unique');
            $table->index(['processing_status', 'received_at']);
            $table->index('type');
        });

        Schema::create('billing_stripe_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('stripe_customer_id', 191);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('business_id', 'billing_stripe_customers_business_unique');
            $table->unique('stripe_customer_id', 'billing_stripe_customers_customer_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_stripe_customers');
        Schema::dropIfExists('billing_stripe_webhook_events');
        Schema::dropIfExists('billing_payment_purchases');
    }
};
