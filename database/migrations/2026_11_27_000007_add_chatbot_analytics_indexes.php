<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analytics query indexes for chatbot operations dashboards.
 *
 * Justified by actual period-scoped aggregate patterns:
 * - conversations created in range (business_id + created_at)
 * - handover events in range (business_id + event_type + created_at)
 * - message role/visibility counts joined via conversation_id
 * - webhook failure scans (business_id + status + received_at)
 *
 * Does not introduce metrics tables or denormalized aggregates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->index(['business_id', 'created_at'], 'conversations_business_created_at_index');
        });

        Schema::table('conversation_events', function (Blueprint $table) {
            $table->index(
                ['business_id', 'event_type', 'created_at'],
                'conversation_events_business_type_created_index'
            );
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->index(
                ['conversation_id', 'role', 'visibility', 'created_at'],
                'messages_conversation_role_visibility_created_index'
            );
        });

        Schema::table('platform_webhook_events', function (Blueprint $table) {
            $table->index(
                ['business_id', 'status', 'received_at'],
                'platform_webhook_events_business_status_received_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('platform_webhook_events', function (Blueprint $table) {
            $table->dropIndex('platform_webhook_events_business_status_received_index');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_conversation_role_visibility_created_index');
        });

        Schema::table('conversation_events', function (Blueprint $table) {
            $table->dropIndex('conversation_events_business_type_created_index');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_business_created_at_index');
        });
    }
};
