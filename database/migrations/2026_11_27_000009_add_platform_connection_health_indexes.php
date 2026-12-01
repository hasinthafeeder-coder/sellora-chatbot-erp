<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for Control Center / analytics connection-health lookups.
 *
 * Justified by bounded per-connection aggregates:
 * - MAX(last_customer_inbound_at) grouped by platform_connection_id
 * - Message delivery timestamps joined via conversations.platform_connection_id
 * - Webhook failure counts filtered by platform_connection_id + status + received_at
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->index(
                ['platform_connection_id', 'last_customer_inbound_at'],
                'conversations_platform_connection_inbound_index'
            );
        });

        Schema::table('platform_webhook_events', function (Blueprint $table) {
            $table->index(
                ['platform_connection_id', 'status', 'received_at'],
                'platform_webhook_events_connection_status_received_index'
            );
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->index(
                ['conversation_id', 'provider_accepted_at'],
                'messages_conversation_provider_accepted_index'
            );
            $table->index(
                ['conversation_id', 'delivered_at'],
                'messages_conversation_delivered_at_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_conversation_delivered_at_index');
            $table->dropIndex('messages_conversation_provider_accepted_index');
        });

        Schema::table('platform_webhook_events', function (Blueprint $table) {
            $table->dropIndex('platform_webhook_events_connection_status_received_index');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_platform_connection_inbound_index');
        });
    }
};
