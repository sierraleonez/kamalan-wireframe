<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V2: unggahan multipart langsung ke R2. s3_upload_id menyimpan UploadId multipart (untuk
 * Complete/AbortMultipartUpload); expected_bytes = ukuran yang dipilih browser saat mulai
 * (sebelum unggah); bytes = ukuran objek sebenarnya dari HeadObject setelah selesai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->string('s3_upload_id')->nullable()->after('tmp_key');
            $t->unsignedBigInteger('expected_bytes')->nullable()->after('bytes');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_videos', function (Blueprint $t) {
            $t->dropColumn(['s3_upload_id', 'expected_bytes']);
        });
    }
};
