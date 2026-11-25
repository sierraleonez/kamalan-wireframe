<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Klik WhatsApp lewat /go/{ref}, dihitung di server per hari (tetap akurat walau Umami diblokir ad blocker).
 * Satu baris per hari × kode × jenis acara × tempat tombol.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_clicks', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->string('ref', 20);                     // VNU-0104, BDL-0003, …
            $t->foreignId('vendor_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('bundle_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('type', 40)->default('');       // jenis acara
            $t->string('placement', 20)->default('');  // HOME, LIST, DETAIL, KOLEKSI, SAVED, …
            $t->unsignedInteger('clicks')->default(0);
            $t->unique(['day', 'ref', 'type', 'placement']);
            $t->index(['vendor_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_clicks');
    }
};
