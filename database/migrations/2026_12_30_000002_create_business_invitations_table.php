<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T6: emailed team invitations. Only the SHA-256 hash of the link token is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('role', 32);
            // Null until the queued email has been sent.
            $table->string('token_hash', 64)->nullable()->unique();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'email']);
        });

        // One open invitation per email and business.
        if (in_array(Schema::getConnection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('
                CREATE UNIQUE INDEX business_invitations_open_email_unique
                ON business_invitations (business_id, email)
                WHERE accepted_at IS NULL AND revoked_at IS NULL
            ');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('business_invitations');
    }
};
