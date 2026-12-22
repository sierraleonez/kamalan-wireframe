<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UploadId multipart dari R2 lebih panjang dari 255 karakter, sehingga string(255) membuat
 * CreateMultipartUpload tersimpan gagal ("Data too long for column 's3_upload_id'") dan setiap
 * unggahan video gagal. sqlite di tes tidak menegakkan panjang varchar, jadi ini baru terlihat
 * di MySQL produksi. Kolom diperlebar ke text (nullable tetap).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->text('s3_upload_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->string('s3_upload_id', 255)->nullable()->change();
        });
    }
};
