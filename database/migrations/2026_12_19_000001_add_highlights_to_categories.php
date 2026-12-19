<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sorotan per kategori (kolom JSON): pilihan yang ditawarkan formulir admin untuk bagian Sorotan
 * vendor. Kosong = formulir memakai daftar bawaan di VendorResource::highlights().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->json('highlights')->nullable()->after('hero_interval');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('highlights');
        });
    }
};
