<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T7b: time of the first customer message that arrived while the chatbot was
 * paused or not activated and is still waiting for staff. Null means nothing is
 * waiting. Adds a column and an index only; existing rows are not changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('missed_while_paused_at')->nullable();
            $table->index(['business_id', 'missed_while_paused_at']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'missed_while_paused_at']);
            $table->dropColumn('missed_while_paused_at');
        });
    }
};
