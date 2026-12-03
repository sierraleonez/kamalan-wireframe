<?php

use App\Catalog\CatalogDefaults;
use Illuminate\Database\Migrations\Migration;

/** Kategori Souvenir (harga per pcs) di semua jenis acara. Data baru saja; skema tetap. */
return new class extends Migration
{
    public function up(): void
    {
        CatalogDefaults::souvenir();
    }

    public function down(): void
    {
        // Sengaja kosong: kategori bisa punya vendor; hapus lewat admin kalau perlu.
    }
};
