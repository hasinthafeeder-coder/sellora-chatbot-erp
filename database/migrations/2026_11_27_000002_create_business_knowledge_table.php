<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant-scoped business knowledge for the sales assistant.
 *
 * Does not duplicate businesses.name / currency / timezone.
 * FAQ and free-text policies are untrusted content, never executable instructions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_knowledge', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->text('description')->nullable();
            $table->text('opening_hours')->nullable();
            $table->text('delivery_areas')->nullable();
            $table->text('delivery_fees_rules')->nullable();
            $table->decimal('delivery_fee_amount', 12, 2)->nullable();
            $table->boolean('cod_available')->nullable();
            $table->text('return_exchange_policy')->nullable();
            $table->json('faqs')->nullable();
            $table->text('assistant_instructions')->nullable();
            $table->timestamps();

            $table->unique('business_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_knowledge');
    }
};
