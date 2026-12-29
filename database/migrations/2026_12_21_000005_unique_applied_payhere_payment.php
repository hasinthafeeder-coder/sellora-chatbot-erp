<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A PayHere payment_id may extend a subscription at most once across all
 * agreements. billing_subscriptions is only unique per (business_id,
 * idempotency_key), so concurrent callbacks for different agreements carrying
 * the same (unsigned) payment_id are serialized here instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "CREATE UNIQUE INDEX billing_payhere_notifications_applied_payment_unique
             ON billing_payhere_notifications (payhere_payment_id)
             WHERE payhere_payment_id IS NOT NULL AND outcome IN ('applied', 'resolved_by_admin')"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS billing_payhere_notifications_applied_payment_unique');
    }
};
