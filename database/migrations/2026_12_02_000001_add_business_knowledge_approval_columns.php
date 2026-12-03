<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive owner-approval columns for the business knowledge completeness gate.
 *
 * Null approval means unapproved (including legacy rows). Never auto-approve.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_knowledge', function (Blueprint $table) {
            $table->timestamp('knowledge_approved_at')->nullable()->after('assistant_instructions');
            $table->foreignId('knowledge_approved_by_user_id')
                ->nullable()
                ->after('knowledge_approved_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('knowledge_approved_fingerprint', 64)
                ->nullable()
                ->after('knowledge_approved_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('business_knowledge', function (Blueprint $table) {
            $table->dropConstrainedForeignId('knowledge_approved_by_user_id');
            $table->dropColumn([
                'knowledge_approved_at',
                'knowledge_approved_fingerprint',
            ]);
        });
    }
};
