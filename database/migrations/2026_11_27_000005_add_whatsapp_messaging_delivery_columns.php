<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Cloud API delivery tracking + customer-service window support.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('last_customer_inbound_at')->nullable()->after('last_message_at');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('delivery_status', 32)->nullable()->after('visibility');
            $table->string('provider_message_id')->nullable()->after('delivery_status');
            $table->timestamp('dispatch_attempted_at')->nullable()->after('provider_message_id');
            $table->timestamp('provider_accepted_at')->nullable()->after('dispatch_attempted_at');
            $table->timestamp('delivered_at')->nullable()->after('provider_accepted_at');
            $table->timestamp('read_at')->nullable()->after('delivered_at');
            $table->timestamp('failed_at')->nullable()->after('read_at');
            $table->string('delivery_error', 500)->nullable()->after('failed_at');
            $table->boolean('auto_reply')->default(false)->after('delivery_error');

            $table->index(['conversation_id', 'delivery_status']);
            $table->index(['provider_message_id']);
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('
                CREATE UNIQUE INDEX messages_provider_message_id_unique
                ON messages (provider_message_id)
                WHERE provider_message_id IS NOT NULL
            ');
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS messages_provider_message_id_unique');
        }

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'delivery_status']);
            $table->dropIndex(['provider_message_id']);
            $table->dropColumn([
                'delivery_status',
                'provider_message_id',
                'dispatch_attempted_at',
                'provider_accepted_at',
                'delivered_at',
                'read_at',
                'failed_at',
                'delivery_error',
                'auto_reply',
            ]);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('last_customer_inbound_at');
        });
    }
};
