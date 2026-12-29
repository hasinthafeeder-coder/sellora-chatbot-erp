<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 4.2: append-only delivery corrections (void / re-delivery) and LD-5
 * resolution of never-issued quantity. Counters are maintained only by the
 * delivery and quantity-resolution services under the order row lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('resolved_unfulfilled_quantity')->default(0)->after('failed_delivery_quantity');
        });

        Schema::table('order_delivery_outcomes', function (Blueprint $table) {
            $table->foreignId('corrects_outcome_id')->nullable()->after('feeder_webhook_event_id')
                ->constrained('order_delivery_outcomes');
        });

        DB::statement("CREATE UNIQUE INDEX order_delivery_outcomes_single_void ON order_delivery_outcomes (corrects_outcome_id) WHERE outcome = 'voided'");

        Schema::create('order_quantity_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 255);
            $table->timestamp('occurred_at');
            $table->string('reason', 120);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'order_id']);
        });

        Schema::create('order_quantity_resolution_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_quantity_resolution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items');
            $table->unsignedInteger('quantity');
            $table->timestamps();

            $table->unique(['order_quantity_resolution_id', 'order_item_id'], 'order_qty_resolution_lines_unique');
            $table->index('order_item_id');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('
                ALTER TABLE order_items
                ADD CONSTRAINT order_items_resolved_within_unissued
                CHECK (fulfilled_quantity + resolved_unfulfilled_quantity <= quantity)
            ');
            DB::statement('
                ALTER TABLE order_quantity_resolution_lines
                ADD CONSTRAINT order_quantity_resolution_lines_quantity_positive
                CHECK (quantity > 0)
            ');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_quantity_resolution_lines');
        Schema::dropIfExists('order_quantity_resolutions');

        DB::statement('DROP INDEX IF EXISTS order_delivery_outcomes_single_void');

        Schema::table('order_delivery_outcomes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corrects_outcome_id');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_resolved_within_unissued');
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('resolved_unfulfilled_quantity');
        });
    }
};
