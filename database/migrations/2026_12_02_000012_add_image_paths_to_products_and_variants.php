<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive product/variant image path columns for tenant-owned catalog media.
 * Paths are relative to the private product_images disk — never public URLs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('image_path', 512)->nullable()->after('description');
            $table->string('image_mime', 100)->nullable()->after('image_path');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('image_path', 512)->nullable()->after('name');
            $table->string('image_mime', 100)->nullable()->after('image_path');
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn(['image_path', 'image_mime']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['image_path', 'image_mime']);
        });
    }
};
