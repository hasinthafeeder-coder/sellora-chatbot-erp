<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T11: per-tenant WhatsApp delivery pricing from Meta status webhooks.
 * Stores Meta's billable classification only; no money amounts. No data is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_message_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->foreignId('platform_connection_id')->nullable()->constrained('platform_connections')->nullOnDelete();
            $table->string('provider_message_id');
            $table->boolean('billable')->nullable();
            $table->string('pricing_model', 16)->nullable();
            $table->string('pricing_type', 64)->nullable();
            $table->string('pricing_category', 64)->nullable();
            $table->string('pricing_subtype', 64)->nullable();
            $table->string('provider_status', 32)->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();

            $table->unique('provider_message_id');
            $table->index(['business_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_costs');
    }
};
