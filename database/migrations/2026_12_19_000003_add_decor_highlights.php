<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sorotan kategori Dekorasi: instalasi (include / tidak) dan kustomisasi (bisa / tidak).
 * Tipe dekorasi memakai kolom `setting` (Indoor / Outdoor / both), area layanan `service_area`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->boolean('decor_installation')->nullable();
            $table->boolean('decor_customization')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn(['decor_installation', 'decor_customization']);
        });
    }
};
