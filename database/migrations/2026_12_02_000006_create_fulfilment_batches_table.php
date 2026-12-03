<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase B — fulfilment batches (Decision 7 / spec §7.2).
 *
 * A batch groups one fulfilment/dispatch operation for a confirmed order.
 * Stock is issued per line through the Inventory domain; lines link to the
 * resulting stock movements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fulfilment_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32)->default('open');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'order_id']);
        });

        Schema::create('fulfilment_batch_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fulfilment_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items');
            $table->foreignId('product_variant_id')->constrained('product_variants');
            $table->unsignedInteger('quantity');
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->timestamps();

            $table->index('order_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fulfilment_batch_lines');
        Schema::dropIfExists('fulfilment_batches');
    }
};
