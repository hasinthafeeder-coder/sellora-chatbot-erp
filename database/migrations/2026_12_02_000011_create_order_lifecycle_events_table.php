<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 32 Phase F — durable order lifecycle events (Decision 12).
 *
 * Events are persisted independent of any outbound delivery. Outbound
 * delivery is disabled by default (`outbound_delivery_status = disabled`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_lifecycle_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staff_inbox_item_id')->nullable()->constrained('staff_inbox_items')->nullOnDelete();
            $table->string('event_type', 64);
            $table->json('payload')->nullable();
            $table->string('outbound_delivery_status', 32)->default('disabled');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'order_id']);
            $table->index(['business_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lifecycle_events');
    }
};
