<?php

use App\Models\Category;
use App\Models\Vendor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Eloquent\Builder;

/**
 * Konversi harga vendor dari jutaan/ribuan ke full rupiah.
 * Harga yang sudah dalam full rupiah (≥ threshold) tidak diubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        $cats = Category::pluck('unit', 'slug');

        foreach (Vendor::with('category')->lazy() as $v) {
            $unit = $cats[$v->category->slug] ?? 'total';

            // Threshold: kalau sudah ≥ 1000 untuk total/acara/hari, atau ≥ 10000 untuk pax/pcs,
            // anggap sudah dalam full rupiah.
            $inJutaan = in_array($unit, ['total', 'acara', 'hari'], true);
            $threshold = $inJutaan ? 1000 : 10000;

            if ($v->price >= $threshold) {
                continue; // sudah full rupiah
            }

            $v->price = $v->price * ($inJutaan ? 1_000_000 : 1_000);
            $v->saveQuietly();
        }
    }

    public function down(): void
    {
        // Tidak bisa dikembalikan secara andal karena ambang batas perkiraan.
    }
};
