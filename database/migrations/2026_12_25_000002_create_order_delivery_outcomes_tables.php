<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only delivery outcomes (LD-12). Per-line counters are maintained only
 * by OrderDeliveryService under the order row lock; delivery never moves stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('delivered_quantity')->default(0)->after('fulfilled_quantity');
            $table->unsignedInteger('failed_delivery_quantity')->default(0)->after('delivered_quantity');
        });

        Schema::create('order_delivery_outcomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('outcome', 32);
            $table->string('source', 32);
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('feeder_connection_id')->nullable()->constrained('feeder_connections')->nullOnDelete();
            $table->foreignId('feeder_webhook_event_id')->nullable()->constrained('feeder_webhook_events')->nullOnDelete();
            $table->string('idempotency_key', 255);
            $table->timestamp('occurred_at');
            $table->string('reason', 120)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'order_id']);
        });

        Schema::create('order_delivery_outcome_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_delivery_outcome_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items');
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->unique(['order_delivery_outcome_id', 'order_item_id']);
            $table->index('order_item_id');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('
                ALTER TABLE order_items
                ADD CONSTRAINT order_items_delivery_within_fulfilled
                CHECK (delivered_quantity + failed_delivery_quantity <= fulfilled_quantity)
            ');
            DB::statement('
                ALTER TABLE order_delivery_outcome_lines
                ADD CONSTRAINT order_delivery_outcome_lines_quantity_positive
                CHECK (quantity > 0)
            ');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_delivery_outcome_lines');
        Schema::dropIfExists('order_delivery_outcomes');

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_delivery_within_fulfilled');
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['delivered_quantity', 'failed_delivery_quantity']);
        });
    }
};
