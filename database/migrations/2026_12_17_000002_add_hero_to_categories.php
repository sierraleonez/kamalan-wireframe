<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Banner carousel per kategori: JSON [{image, alt}, …] dan detik per foto. Hanya menambah kolom nullable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $t) {
            $t->json('hero_slides')->nullable();
            $t->unsignedTinyInteger('hero_interval')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $t) {
            $t->dropColumn(['hero_slides', 'hero_interval']);
        });
    }
};
