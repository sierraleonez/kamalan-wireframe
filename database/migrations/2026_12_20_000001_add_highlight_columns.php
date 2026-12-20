<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom Sorotan tambahan untuk catering, dokumentasi, audio visual, dan souvenir:
 * - catering: gaya layanan teks bebas (service_style_text, menggantikan daftar centang service_style)
 * - dokumentasi: layanan foto/video/live streaming (doc_type), area layanan memakai service_area,
 *   minimal durasi memakai specs.duration_min.
 * - av-produksi: lingkup layanan (av_scope), tipe indoor/outdoor memakai setting,
 *   operator (av_operator), kapasitas memakai cap_min/cap_max.
 * - souvenir: tipe (souvenir_type), kustomisasi (souvenir_customization), minimum order memakai specs.min_order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->string('service_style_text', 120)->nullable();
            $table->string('doc_type', 60)->nullable();
            $table->string('av_scope', 60)->nullable();
            $table->boolean('av_operator')->nullable();
            $table->string('souvenir_type', 60)->nullable();
            $table->boolean('souvenir_customization')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn(['service_style_text', 'doc_type', 'av_scope', 'av_operator', 'souvenir_type', 'souvenir_customization']);
        });
    }
};
