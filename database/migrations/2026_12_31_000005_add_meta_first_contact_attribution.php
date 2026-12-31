<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T12: first-contact Meta attribution fields and Instant Form lead rows.
 * Additive only. No existing data is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_attributions', function (Blueprint $table) {
            $table->string('leadgen_id', 64)->nullable()->after('ctwa_clid');
            $table->string('form_id', 191)->nullable()->after('leadgen_id');
            $table->string('adgroup_id', 191)->nullable()->after('ad_id');
            $table->index(['business_id', 'leadgen_id']);
        });

        Schema::create('meta_page_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('page_id', 64);
            $table->string('leadgen_id', 64);
            $table->string('form_id', 191)->nullable();
            $table->string('ad_id', 191)->nullable();
            $table->string('adgroup_id', 191)->nullable();
            $table->timestamp('lead_created_at')->nullable();
            $table->string('full_name', 191)->nullable();
            $table->string('phone', 64)->nullable();
            $table->string('email', 191)->nullable();
            $table->json('raw_webhook')->nullable();
            $table->json('raw_lead')->nullable();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('retrieval_status', 32)->default('pending');
            $table->timestamps();

            $table->unique(['business_id', 'leadgen_id']);
            $table->index(['business_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_page_leads');

        Schema::table('conversation_attributions', function (Blueprint $table) {
            $table->dropIndex(['business_id', 'leadgen_id']);
            $table->dropColumn(['leadgen_id', 'form_id', 'adgroup_id']);
        });
    }
};
