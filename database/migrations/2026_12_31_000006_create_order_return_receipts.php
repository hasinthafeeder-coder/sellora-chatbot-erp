<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T13 / LD-13: append-only return receipts after a failed delivery.
 * Failed delivery itself still never restocks. Only sellable received units
 * return to available stock. Additive only; existing rows stay unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('returned_quantity')->default(0)->after('resolved_unfulfilled_quantity');
            $table->unsignedInteger('sellable_returned_quantity')->default(0)->after('returned_quantity');
        });

        Schema::create('order_return_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_delivery_outcome_id')->constrained('order_delivery_outcomes');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 255);
            $table->timestamp('occurred_at');
            $table->string('reason', 120);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'order_id']);
            $table->index('order_delivery_outcome_id');
        });

        Schema::create('order_return_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_return_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items');
            $table->unsignedInteger('received_quantity');
            $table->unsignedInteger('sellable_quantity');
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements');
            $table->timestamps();

            $table->unique(['order_return_receipt_id', 'order_item_id'], 'order_return_receipt_lines_unique');
            $table->index('order_item_id');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('
                ALTER TABLE order_items
                ADD CONSTRAINT order_items_returned_within_failed
                CHECK (returned_quantity <= failed_delivery_quantity)
            ');
            DB::statement('
                ALTER TABLE order_items
                ADD CONSTRAINT order_items_sellable_returned_within_returned
                CHECK (sellable_returned_quantity <= returned_quantity)
            ');
            DB::statement('
                ALTER TABLE order_return_receipt_lines
                ADD CONSTRAINT order_return_receipt_lines_quantities
                CHECK (received_quantity > 0 AND sellable_quantity >= 0 AND sellable_quantity <= received_quantity)
            ');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_return_receipt_lines');
        Schema::dropIfExists('order_return_receipts');

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_returned_within_failed');
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_sellable_returned_within_returned');
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['returned_quantity', 'sellable_returned_quantity']);
        });
    }
};
