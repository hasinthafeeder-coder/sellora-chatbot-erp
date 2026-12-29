<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inbound Feeder webhook inbox. Rows are written only after signature and
 * grant verification; the business comes from the verified connection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feeder_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feeder_connection_id')->nullable()->constrained('feeder_connections')->nullOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('external_event_id', 191);
            $table->string('event_type', 64);
            $table->string('status', 32);
            $table->string('error_code', 64)->nullable();
            $table->string('order_reference', 64)->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->json('payload');
            $table->string('payload_hash', 64);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['feeder_connection_id', 'external_event_id']);
            $table->index(['business_id', 'status']);
            $table->index(['status', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feeder_webhook_events');
    }
};
