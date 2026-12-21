<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log pencarian tanpa hasil (card P3c-1): kueri yang sudah dirapikan + cakupan (global /
 * {type}/{cat} / {type}/vendor) + filter lain (JSON, nullable). SENGAJA tanpa IP dan tanpa
 * user id: hanya untuk melihat apa yang dicari pengunjung dan tidak ditemukan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_misses', function (Blueprint $t) {
            $t->id();
            $t->string('query', 100);
            $t->string('scope', 120);
            $t->json('filters')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['query', 'scope']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_misses');
    }
};
