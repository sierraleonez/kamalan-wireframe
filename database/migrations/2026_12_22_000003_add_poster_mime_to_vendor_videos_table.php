<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sampul dibuat di browser (V2 lanjutan): WebP bila didukung canvas, JPEG bila tidak. Jenis MIME
 * sampul dicatat di baris supaya /media/video/{video}/poster menyajikan Content-Type yang sama
 * dengan objeknya (baris lama tanpa poster_mime tetap dianggap image/webp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->string('poster_mime')->nullable()->after('poster_key');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->dropColumn('poster_mime');
        });
    }
};
