<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gambar paket harga vendor (paket pricing). Ditampilkan di halaman vendor
 * setelah Fasilitas. Setiap gambar disimpan sebagai WebP tunggal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_packages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $t->string('path');                  // content/packages/{vendor_id}/{hash}.webp
            $t->string('caption', 160)->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
            $t->index(['vendor_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_packages');
    }
};
