<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->string('movement_type', 32);
            $table->integer('quantity_delta');
            $table->unsignedInteger('resulting_quantity');
            $table->text('reason')->nullable();
            $table->string('reference')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'product_variant_id', 'created_at']);
            $table->index(['business_id', 'created_at']);
            $table->index(['product_variant_id', 'created_at']);
            $table->index(['reference']);
        });

        // SQLite in-memory tests do not reliably support ALTER TABLE ADD CONSTRAINT.
        // PostgreSQL gets DB-level guards; the service validates for all drivers.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_check CHECK (movement_type IN ('opening_balance', 'receipt', 'issue', 'adjustment'))");
            DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_resulting_non_negative CHECK (resulting_quantity >= 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
