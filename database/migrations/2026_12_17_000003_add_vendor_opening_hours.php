<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jam operasional vendor (dari–sampai) untuk kotak Sorotan di halaman vendor.
 * Dua kolom TIME yang boleh kosong: aman untuk baris yang sudah ada (tetap NULL sampai diisi), tidak ada yang dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $t) {
            if (! Schema::hasColumn('vendors', 'open_from')) {
                $t->time('open_from')->nullable()->after('cap_max');
            }
            if (! Schema::hasColumn('vendors', 'open_to')) {
                $t->time('open_to')->nullable()->after('open_from');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $t) {
            foreach (['open_from', 'open_to'] as $col) {
                if (Schema::hasColumn('vendors', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
