<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video vendor. File (mp4 hasil konversi 720p, poster, potongan unggahan sementara) disimpan di
 * disk r2_private; tabel ini hanya mencatat kunci objeknya.
 * vendor_id boleh kosong dulu: unggahan sementara dari halaman buat vendor (upload_token, V2)
 * ditautkan ke vendor setelah vendornya tersimpan. media:prune-video-tmp menghapus yang telantar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_videos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vendor_id')->nullable()->constrained()->cascadeOnDelete();
            $t->uuid('upload_token')->nullable()->index();   // unggahan sementara di halaman buat vendor
            $t->string('tmp_key')->nullable();               // file unggahan asli / potongan sementara
            $t->string('key')->nullable();                   // mp4 final 720p H.264
            $t->string('poster_key')->nullable();            // gambar sampul hasil konversi (V3)
            $t->string('status', 16)->default('uploading')->index();   // uploading|processing|ready|failed
            $t->text('error')->nullable();
            $t->unsignedInteger('duration_s')->nullable();
            $t->unsignedInteger('width')->nullable();
            $t->unsignedInteger('height')->nullable();
            $t->unsignedBigInteger('bytes')->nullable();
            $t->string('caption', 160)->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
            $t->index(['vendor_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_videos');
    }
};
