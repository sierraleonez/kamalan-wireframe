<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dua isian baru untuk catering: gaya layanan (Sorotan) dan tipe katering (Fasilitas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $t) {
            $t->string('service_style', 60)->nullable()->after('setting');
            $t->string('catering_type', 60)->nullable()->after('service_style');
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $t) {
            $t->dropColumn(['service_style', 'catering_type']);
        });
    }
};
