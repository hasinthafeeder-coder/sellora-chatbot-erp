<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-business Conversions API destination on the existing Meta Marketing
 * connection. Off by default: no business shares conversion events until its
 * own member opts in and the dataset is verified against its own WABA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meta_marketing_connections', function (Blueprint $table) {
            $table->string('capi_dataset_id', 64)->nullable()->after('ad_account_name');
            $table->string('capi_waba_id', 64)->nullable()->after('capi_dataset_id');
            $table->timestamp('capi_dataset_verified_at')->nullable()->after('capi_waba_id');
            $table->boolean('capi_enabled')->default(false)->after('capi_dataset_verified_at');
            $table->timestamp('capi_enabled_at')->nullable()->after('capi_enabled');
            $table->foreignId('capi_enabled_by_user_id')->nullable()->after('capi_enabled_at')
                ->constrained('users')->nullOnDelete();
            $table->string('capi_last_error', 500)->nullable()->after('capi_enabled_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('meta_marketing_connections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('capi_enabled_by_user_id');
            $table->dropColumn([
                'capi_dataset_id',
                'capi_waba_id',
                'capi_dataset_verified_at',
                'capi_enabled',
                'capi_enabled_at',
                'capi_last_error',
            ]);
        });
    }
};
