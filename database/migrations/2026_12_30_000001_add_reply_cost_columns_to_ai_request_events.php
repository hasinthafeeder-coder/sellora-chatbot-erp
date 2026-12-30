<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token detail and internal cost per AI call, grouped per customer reply.
 *
 * Additive and nullable: existing rows are untouched. cost_usd keeps 10 decimals
 * because one call can cost far less than a cent; it is internal cost tracking,
 * never a customer charge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_request_events', function (Blueprint $table) {
            $table->string('reply_key', 80)->nullable();
            $table->string('purpose', 32)->nullable();
            $table->unsignedInteger('cached_input_tokens')->nullable();
            $table->unsignedInteger('audio_input_tokens')->nullable();
            $table->unsignedInteger('thinking_tokens')->nullable();
            $table->decimal('cost_usd', 18, 10)->nullable();
            $table->string('price_version', 32)->nullable();

            $table->index(['business_id', 'reply_key'], 'ai_request_events_business_reply_index');
        });
    }

    public function down(): void
    {
        Schema::table('ai_request_events', function (Blueprint $table) {
            $table->dropIndex('ai_request_events_business_reply_index');
            $table->dropColumn([
                'reply_key',
                'purpose',
                'cached_input_tokens',
                'audio_input_tokens',
                'thinking_tokens',
                'cost_usd',
                'price_version',
            ]);
        });
    }
};
