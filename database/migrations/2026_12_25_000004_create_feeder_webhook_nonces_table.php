<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable single-use nonces for the inbound Feeder webhook. Rows are written
 * only after the signature verifies and can be pruned once expired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feeder_webhook_nonces', function (Blueprint $table) {
            $table->id();
            $table->char('nonce_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feeder_webhook_nonces');
    }
};
