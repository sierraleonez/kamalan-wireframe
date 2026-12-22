<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V3 (konversi video di server dimatikan): unggahan yang selesai langsung 'ready' dan disajikan
 * apa adanya, jadi jenis MIME unggahan aslinya dicatat di baris untuk header Content-Type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->string('mime')->nullable()->after('key');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->dropColumn('mime');
        });
    }
};
