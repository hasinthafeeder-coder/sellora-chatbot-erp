<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conversation inbox + human handover foundation.
 *
 * Compatibility: legacy status "open" is migrated to "ai_handling".
 * Existing needs_human / handed_over_at remain and stay synchronized by services.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('assigned_to_user_id')
                ->nullable()
                ->after('handed_over_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('assigned_at')->nullable()->after('assigned_to_user_id');
            $table->string('handover_reason', 64)->nullable()->after('assigned_at');
            $table->timestamp('last_message_at')->nullable()->after('handover_reason');
            $table->timestamp('resolved_at')->nullable()->after('last_message_at');
            $table->foreignId('platform_connection_id')
                ->nullable()
                ->after('resolved_at')
                ->constrained('platform_connections')
                ->nullOnDelete();

            $table->index(['business_id', 'status']);
            $table->index(['business_id', 'needs_human']);
            $table->index(['business_id', 'channel']);
            $table->index(['business_id', 'last_message_at']);
            $table->index(['business_id', 'assigned_to_user_id']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('visibility', 32)->default('customer')->after('role');
            $table->index(['conversation_id', 'visibility']);
        });

        Schema::create('conversation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 64);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['business_id', 'conversation_id', 'created_at']);
            $table->index(['business_id', 'event_type']);
        });

        $this->backfillConversationLifecycle();
        $this->backfillLastMessageAt();
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_events');

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'visibility']);
            $table->dropColumn('visibility');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'status']);
            $table->dropIndex(['business_id', 'needs_human']);
            $table->dropIndex(['business_id', 'channel']);
            $table->dropIndex(['business_id', 'last_message_at']);
            $table->dropIndex(['business_id', 'assigned_to_user_id']);
            $table->dropConstrainedForeignId('platform_connection_id');
            $table->dropConstrainedForeignId('assigned_to_user_id');
            $table->dropColumn([
                'assigned_at',
                'handover_reason',
                'last_message_at',
                'resolved_at',
            ]);
        });
    }

    private function backfillConversationLifecycle(): void
    {
        // Legacy "open" → ai_handling. Flagged rows become needs_human.
        DB::table('conversations')
            ->where('needs_human', true)
            ->whereNotIn('status', ['needs_human', 'assigned', 'resolved', 'ai_handling'])
            ->update(['status' => 'needs_human']);

        DB::table('conversations')
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhere('status', 'open')
                    ->orWhere('status', '');
            })
            ->where('needs_human', false)
            ->update(['status' => 'ai_handling']);
    }

    private function backfillLastMessageAt(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('
                UPDATE conversations AS c
                SET last_message_at = m.max_created
                FROM (
                    SELECT conversation_id, MAX(created_at) AS max_created
                    FROM messages
                    GROUP BY conversation_id
                ) AS m
                WHERE c.id = m.conversation_id
            ');

            return;
        }

        // SQLite / other test drivers
        DB::statement('
            UPDATE conversations
            SET last_message_at = (
                SELECT MAX(created_at) FROM messages WHERE messages.conversation_id = conversations.id
            )
            WHERE EXISTS (
                SELECT 1 FROM messages WHERE messages.conversation_id = conversations.id
            )
        ');
    }
};
