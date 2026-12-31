<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T8: Meta deauthorize and data-deletion callbacks.
 *
 * Adds the Facebook Login app-scoped user ID used to match callback requests,
 * plus a confirmation table for deletion status pages. No existing rows are
 * changed and no data is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_connections', function (Blueprint $table) {
            $table->string('meta_user_id', 64)->nullable()->after('external_account_id');
            $table->index('meta_user_id');
        });

        Schema::table('platform_oauth_pending_selections', function (Blueprint $table) {
            $table->string('meta_user_id', 64)->nullable()->after('user_id');
            $table->index('meta_user_id');
        });

        Schema::create('meta_data_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->string('confirmation_code', 64)->unique();
            $table->string('meta_user_id', 64)->index();
            $table->string('status', 32);
            $table->unsignedInteger('connections_cleared')->default(0);
            $table->unsignedInteger('pending_selections_cleared')->default(0);
            $table->text('status_detail')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_data_deletion_requests');

        Schema::table('platform_oauth_pending_selections', function (Blueprint $table) {
            $table->dropIndex(['meta_user_id']);
            $table->dropColumn('meta_user_id');
        });

        Schema::table('platform_connections', function (Blueprint $table) {
            $table->dropIndex(['meta_user_id']);
            $table->dropColumn('meta_user_id');
        });
    }
};
