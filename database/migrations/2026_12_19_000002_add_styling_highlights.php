<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sorotan kategori Beauty and Styling: tipe layanan (MUA, sewa pakaian, salon) dan layanan ke rumah.
 * Venue dan dekorasi memakai kolom `setting` (Indoor / Outdoor / both), hiburan `entertainment_type`;
 * dekorasi dan kategori lain memakai `service_area` (area layanan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('styling_type', 60)->nullable();
            $table->boolean('home_service')->nullable();
        });

        // Data bawaan untuk situs berjalan (seeder hanya untuk instalasi baru).
        \App\Catalog\CatalogDefaults::decorCorporate();
        \App\Catalog\CatalogDefaults::beauty();
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn(['styling_type', 'home_service']);
        });
    }
};
