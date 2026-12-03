<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase C — order payments (Decision 9 / spec §7.3).
 *
 * Payment state is tracked separately from `orders.status`. Evidence is not
 * payment: bank-transfer evidence moves a record to `under_review`; only an
 * explicit staff decision marks it `paid`.
 *
 * `(business_id, reference)` and `(business_id, idempotency_key)` are unique;
 * NULLs are distinct on supported drivers, so the application enforces
 * non-empty uniqueness by normalising blanks to NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('method', 32);
            $table->string('status', 32)->default('pending');
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3);
            $table->string('reference')->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('evidence_path')->nullable();
            $table->string('evidence_original_name')->nullable();
            $table->text('decision_notes')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'reference']);
            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payments');
    }
};
