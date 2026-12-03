<?php

namespace App\Catalog;

use App\Models\Category;
use App\Models\CategoryOccasion;
use App\Models\Occasion;
use App\Models\Vendor;

/** Perubahan data bawaan yang dipakai bersama oleh migrasi (situs berjalan) dan seeder (instalasi baru). */
final class CatalogDefaults
{
    /**
     * AV / produksi tampil di semua jenis acara, dan semua vendor AV melayani semuanya.
     * Judul H1 mengikuti judul venue jenis acara itu: "Venue pernikahan" → "AV dan produksi pernikahan".
     */
    public static function avEverywhere(): void
    {
        $av = Category::where('slug', 'av-produksi')->first();
        $venue = Category::where('slug', 'venue')->first();
        if (! $av || ! $venue) {
            return;
        }

        $occasions = Occasion::orderBy('sort')->get();
        foreach ($occasions as $occ) {
            if (CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $av->id])->exists()) {
                continue;
            }
            $venueH1 = CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $venue->id])->value('h1');
            CategoryOccasion::forceCreate([
                'occasion_id' => $occ->id,
                'category_id' => $av->id,
                'h1' => 'AV dan produksi '.($venueH1 ? preg_replace('/^Venue\s+/u', '', $venueH1) : mb_strtolower($occ->name)),
                'sort' => (int) CategoryOccasion::where('occasion_id', $occ->id)->max('sort') + 1,
            ]);
        }

        foreach (Vendor::where('category_id', $av->id)->get() as $vendor) {
            $vendor->occasions()->syncWithoutDetaching($occasions->pluck('id'));
        }

        Catalog::flush();
    }

    /**
     * Kategori Souvenir (Des 2026): harga per pcs, di semua jenis acara, sebelum AV / produksi.
     * Dipanggil migrasi (situs berjalan) dan seeder (instalasi baru); aman dipanggil berulang.
     */
    public static function souvenir(): void
    {
        if (! Category::where('slug', 'venue')->exists() || Category::where('slug', 'souvenir')->exists()) {
            return;
        }
        $av = Category::where('slug', 'av-produksi')->first();
        $sort = $av ? $av->sort : (int) Category::max('sort') + 1;
        Category::where('sort', '>=', $sort)->increment('sort');
        $cat = Category::forceCreate(['slug' => 'souvenir', 'name' => 'Souvenir', 'code' => 'SVN', 'unit' => 'pcs', 'sort' => $sort]);

        $h1 = [
            'wedding' => 'Souvenir pernikahan',
            'corporate' => 'Souvenir dan merchandise kantor',
            'ulang-tahun' => 'Souvenir ulang tahun',
            'baby-kids' => 'Souvenir acara bayi & anak',
            'social-gathering' => 'Souvenir acara kumpul-kumpul',
            'perayaan' => 'Souvenir perayaan',
        ];
        foreach (Occasion::orderBy('sort')->get() as $occ) {
            // Sebelum AV / produksi di urutan kategori jenis acara itu.
            $avLink = $av ? CategoryOccasion::where(['occasion_id' => $occ->id, 'category_id' => $av->id])->first() : null;
            $at = $avLink ? $avLink->sort : (int) CategoryOccasion::where('occasion_id', $occ->id)->max('sort') + 1;
            CategoryOccasion::where('occasion_id', $occ->id)->where('sort', '>=', $at)->increment('sort');
            CategoryOccasion::forceCreate([
                'occasion_id' => $occ->id, 'category_id' => $cat->id, 'sort' => $at,
                'h1' => $h1[$occ->slug] ?? 'Souvenir '.mb_strtolower($occ->name),
            ]);
        }

        Catalog::flush();
    }
}
